#Requires -Version 5.1
# A9 startup runs under the existing launcher's operation lock. No nested launcher.
function Get-AydraStartupRefusal([object[]]$Output) {
    foreach ($item in $Output) {
        $line = [string]$item
        if ($line -cmatch '^A9 refused: [A-Za-z0-9 _.,:/\\()\-]{1,240}$') { return $line }
    }
    return $null
}
function Get-AydraStartupInputs([string]$Repo,[string]$Root,[string]$Server) {
    $python = Get-Command python.exe -CommandType Application -ErrorAction Stop | Select-Object -First 1
    $argsList = @('-B',(Join-Path $Repo 'deployment/docker/AydraStartup.py'),'--repo',$Repo)
    if ($Root) { $argsList += @('--root',$Root) }
    if ($Server) { $argsList += @('--server',$Server) }
    if ($Root -and $script:AydraSyncRecoveryHash) { $argsList += @('--sync-recovery-sha',$script:AydraSyncRecoveryHash) }
    $result = @(& $python.Source @argsList 2>&1)
    $exitCode = $LASTEXITCODE
    if ($exitCode -ne 0 -or $result.Count -ne 1 -or $result[0] -cnotmatch '^[0-9a-f]{64}$') {
        $refusal = Get-AydraStartupRefusal $result
        if ($refusal) { throw $refusal }
        throw 'A9 startup checks refused; diagnostic unavailable. Review sources or recover-maintenance.'
    }
    return $result[0]
}
function Assert-AydraStartupInputs([string]$Repo,[string]$Expected) {
    if ($Expected -cnotmatch '^[0-9a-f]{64}$' -or (Get-AydraStartupInputs $Repo) -cne $Expected) { throw 'A9 source inputs changed; startup/maintenance refused.' }
}
function Assert-AydraStartupProof($Proof,[string]$Root,[string]$Repo) {
    Assert-AydraNoInterruptedSync $Root
    Assert-AydraDevDataReview $Root
    if (-not $Proof -or $Proof.status -cne 'ready' -or $Proof.server -cnotmatch '^[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}$' -or (Get-AydraStartupInputs $Repo $Root $Proof.server) -cne $Proof.inputs) { throw 'A9 startup proof invalid or sources changed. Restart DEV command.' }
    if ((Get-AydraDevDataFingerprint) -cne $Proof.data_fingerprint) { throw 'A9 data fingerprint changed.' }
}
function Invoke-AydraStartupMaintenance($Profile,[string]$Root,[string]$Repo,[switch]$ReadOnly,[switch]$Manual) {
    if ($Profile.Mode -cne 'dev' -or -not $Profile.Initialized) { throw 'A9 requires initialized DEV.' }
    if ($script:AydraSyncRecoveryHash -and -not $ReadOnly) { throw 'DEV sync recovery allows read-only A9 only.' }
    Assert-AydraNoDevWatcher $Root
    Assert-AydraNoInterruptedSync $Root
    if ((Invoke-AydraDocker @('ps','-q','--filter','label=com.docker.compose.project=aydra-dev')).Trim()) { throw 'A9 requires stopped DEV. Use stop dev, then dev again.' }
    $initial = Get-AydraStartupInputs $Repo $Root
    . (Join-Path $Repo 'deployment/docker/AydraMaintenance.ps1')
    # Separate central migrations, additive seeders, free-plan upgrade and final inspection.
    for ($pass=0; $pass -lt 5; $pass++) {
        $state = @{status='cancelled';inputs=$initial;read_only=[bool]$ReadOnly;automatic=(-not $Manual -and -not $ReadOnly)}
        if ($pass -gt 0 -and (Get-AydraStartupInputs $Repo $Root) -cne $initial) { throw 'A9 sources changed between maintenance stages.' }
        Invoke-AydraMaintenance -Profile $Profile -Root $Root -Repo $Repo -Apply -SeedPending -StartupState $state | Out-Host
        if ($state.status -ceq 'ready') {
            $freeState = @{status='cancelled';inputs=$initial;read_only=[bool]$ReadOnly;automatic=(-not $Manual -and -not $ReadOnly)}
            Invoke-AydraMaintenance -Profile $Profile -Root $Root -Repo $Repo -Apply -FreePlanUpgrade -StartupState $freeState | Out-Host
            if ($freeState.status -ceq 'seeders_applied') { continue }
            if ($freeState.status -cne 'ready') { throw 'A9 free plan maintenance cancelled or not verified. DEV remains stopped.' }
            $state = $freeState
            $record = Join-Path $Profile.Directory 'data-source-review.txt'
            $approved = if (Test-Path -LiteralPath $record) { [IO.File]::ReadAllText((Get-AydraPrivateFile $record).Path).Trim() } else { '' }
            if ($approved -cne $state.data_fingerprint) {
                if ($ReadOnly) { throw 'A9 source approval required. DEV remains stopped; run dev explicitly.' }
                if ($Manual) {
                    Write-Host 'Review the reported data source changes. Tenant migrations still use Laravel deployments.' -ForegroundColor Yellow
                    if ([Console]::IsInputRedirected -or (Read-Host 'Approve reviewed database sources for startup? Type APPROVE-DATA') -cne 'APPROVE-DATA') { throw 'A9 source approval cancelled; DEV remains stopped.' }
                } else {
                    Write-Host 'A9 automatic: recording checked source inputs; no tenant migration authorized.'
                }
                if ((Get-AydraStartupInputs $Repo $Root $state.server) -cne $initial -or (Get-AydraDevDataFingerprint) -cne $state.data_fingerprint) { throw 'Sources changed after review.' }
                Write-AydraText $record $state.data_fingerprint
                Write-Host '[PASS] A9_DATA_SOURCE_REVIEW_APPROVED' -ForegroundColor Green
            }
            Write-Host '[PASS] A9_STARTUP_PREFLIGHT_READY' -ForegroundColor Green
            return $state
        }
        if ($ReadOnly) { throw 'A9 reconciliation requires explicit maintenance. DEV remains stopped.' }
        if ($state.status -cnotin @('central_applied','seeders_applied')) { throw 'A9 maintenance cancelled or not verified. DEV remains stopped.' }
    }
    throw 'A9 maintenance stage limit exceeded; DEV remains stopped.'
}


# Optional demo failures are tolerated only before the mutating demo phase.
# Keep all startup/source/incident checks outside this exception boundary.
function Invoke-AydraOptionalDemoReadOnly($Profile,[string]$Root,[string]$Repo,[string]$Expected,[scriptblock]$Action,[switch]$Manual,[ValidateSet('source','probe')][string]$Stage) {
    try {
        $output = $null
        for ($attempt=1; $attempt -le 2; $attempt++) {
            try { $output = & $Action; break }
            catch {
                if ($attempt -ne 1 -or $_.Exception.Message -cne 'Docker command timed out.') { throw }
                Assert-AydraNoDevWatcher $Root
                Assert-AydraNoInterruptedSync $Root
                Assert-AydraNoMaintenanceIncident $Root
                if ((Get-AydraStartupInputs $Repo $Root) -cne $Expected) { throw 'DEV sources changed during demo retry.' }
                Assert-AydraDevDataReview $Root
                Start-Sleep -Seconds 5
                Write-Host "[RETRY] DEV_DEMO_READ_ONLY stage=$Stage" -ForegroundColor Yellow
            }
        }
        return [pscustomobject]@{available=$true;output=$output}
    } catch {
        if ($Manual) { throw }
        $reason = 'probe_failed'
        if ($_.Exception.Message -ceq 'Docker command timed out.') { $reason = 'timeout' }
        elseif ($_.Exception.Message -ceq 'DEV demo seeder does not match reviewed source.') { $reason = 'source_mismatch' }
        elseif ($_.Exception.Message -match '^Docker command failed \(exit ([0-9]+)\)\.') { $reason = 'docker_exit_' + $Matches[1] }
        Write-Warning "DEV_DEMO_DIAGNOSTIC stage=$Stage reason=$reason"
        Assert-AydraNoDevWatcher $Root
        Assert-AydraNoInterruptedSync $Root
        Assert-AydraNoMaintenanceIncident $Root
        if ((Get-AydraStartupInputs $Repo $Root) -cne $Expected) { throw 'DEV sources changed during demo probe. Restart refused.' }
        Assert-AydraDevDataReview $Root
        # Do not tolerate a failed health check or a failed data/source guard.
        Show-AydraReady $Profile | Out-Host
        Write-Warning 'DEMO non disponible: verification facultative en echec, avant toute initialisation. DEV reste actif. Aucune boutique demo recreee ni reparation destructive.'
        Write-Host '[SKIP] DEV_DEMO_READ_ONLY_FAILED (not a demo success)' -ForegroundColor Yellow
        return [pscustomobject]@{available=$false;output=$null}
    }
}

# Runs under operation.lock after a verified DEV startup, before the watcher.
function Invoke-AydraStorefrontDemo($Profile,[string]$Root,[string]$Repo,$Profiles,[string]$HistoricalDirectory,[switch]$Manual) {
    if ($Profile.Mode -cne 'dev' -or -not $Profile.Initialized -or $script:AydraSyncRecoveryHash) { throw 'Demo startup requires normal initialized DEV.' }
    Assert-AydraNoDevWatcher $Root
    Assert-AydraNoInterruptedSync $Root
    Assert-AydraNoMaintenanceIncident $Root
    # AYDRA AUTO-DEMO CREDENTIALS v1
    $configPath = Join-Path $Root 'storefront-demo.json'
    $createDemoConfig = -not (Test-Path -LiteralPath $configPath)
    $generatedPassword = $null
    $generatedEmail = $null
    if (-not $createDemoConfig) {
        $credentialFile = Get-AydraPrivateFile $configPath
        $credentials = [IO.File]::ReadAllText($credentialFile.Path)
        if ($credentials.Length -gt 4096) { throw 'Invalid private demo configuration.' }
    }
    $initial = Get-AydraStartupInputs $Repo $Root
    $sourcePath = Join-Path $Repo 'database/seeders/Central/LocalStorefrontDemoSeeder.php'
    $seederHash = (Get-FileHash -LiteralPath $sourcePath -Algorithm SHA256).Hash.ToLowerInvariant()
    function Assert-DemoContainerSource {
        $proof = (Invoke-AydraCompose -Profile $Profile -Arguments @('exec','-T','provisioning','sha256sum','/app/database/seeders/Central/LocalStorefrontDemoSeeder.php')).Trim()
        if ($proof -cnotmatch ('^'+$seederHash+'\s+/app/database/seeders/Central/LocalStorefrontDemoSeeder\.php$')) { throw 'DEV demo seeder does not match reviewed source.' }
    }
    $sourceResult = Invoke-AydraOptionalDemoReadOnly -Profile $Profile -Root $Root -Repo $Repo -Expected $initial -Manual:$Manual -Stage source -Action {
        Assert-DemoContainerSource
    }
    if (-not $sourceResult.available) { return }
    if ($createDemoConfig) {
        # AYDRA FIXED DEV DEMO v2: public test credentials, never production secrets.
        # Existing private configurations are deliberately preserved.
        $generatedEmail = 'merchant@example.test'
        $generatedPassword = 'LocalTest!2026-Owner'
        $hashCode = 'echo password_hash(stream_get_contents(STDIN), PASSWORD_BCRYPT, ["cost" => 12]);'
        $passwordHash = (Invoke-AydraCompose -Profile $Profile -Arguments @('exec','-T','provisioning','php','-r',$hashCode) -InputText $generatedPassword -Timeout 60).Trim()
        if ($passwordHash -cnotmatch '^\$2y\$12\$[./A-Za-z0-9]{53}$') { throw 'Invalid generated demo password hash.' }
        $credentials = [ordered]@{email=$generatedEmail;password_hash=$passwordHash} | ConvertTo-Json -Compress
        $passwordHash = $null
    }
    $command = @('provisioning','/usr/local/bin/aydra-with-secrets','php','artisan','db:seed','--class=Database\Seeders\Central\LocalStorefrontDemoSeeder','--no-interaction')
    $demoEnv = @('-e','MAIL_MAILER=array','-e','AYDRA_GMAIL_SMTP=0','-e','MAIL_URL=')
    $probeResult = Invoke-AydraOptionalDemoReadOnly -Profile $Profile -Root $Root -Repo $Repo -Expected $initial -Manual:$Manual -Stage probe -Action {
        Invoke-AydraCompose -Profile $Profile -Arguments (@('exec','-T') + $demoEnv + @('-e','AYDRA_DEMO_MODE=probe') + $command) -InputText $credentials -Timeout 120
    }
    if (-not $probeResult.available) { return }
    $probe = $probeResult.output
    if ($probe -match '\[PASS\] DEMO_ALREADY_INITIALIZED') { Write-Host '[PASS] DEMO_ALREADY_INITIALIZED' -ForegroundColor Green; return }
    if ($probe -match '\[SKIP\] DEMO_ACCOUNT_ARCHIVED') { Write-Warning 'DEMO skipped: the configured account is archived. No account or password changed.'; return }
    if ($probe -match '\[SKIP\] DEMO_ACCOUNT_CONFLICT') { Write-Warning 'DEMO skipped: account identity or eligibility conflict. No account or password changed.'; return }
    if ($probe -notmatch '\[INFO\] DEMO_PENDING') { throw 'Invalid read-only DEV demo probe.' }
    if ($Manual -and ([Console]::IsInputRedirected -or (Read-Host 'Initialize DEV demo shops? Type DEMO') -cne 'DEMO')) { Write-Host 'Demo initialization cancelled.'; return }
    $python = Get-Command python.exe -CommandType Application -ErrorAction Stop | Select-Object -First 1
    $verifyArgs = @('-B',(Join-Path $Repo 'deployment/docker/AydraStartup.py'),'--repo',$Repo,'--root',$Root,'--verify-demo-inputs')
    $verified = @(& $python.Source @verifyArgs)
    if ($LASTEXITCODE -ne 0 -or $verified.Count -ne 1 -or $verified[0] -cne $initial) {
        if ((Get-AydraStartupInputs $Repo $Root) -cne $initial) { throw 'Sources changed before demo initialization.' }
        Write-Host 'DEV demo requires current application sources; controlled reconciliation.' -ForegroundColor Yellow
        Repair-AydraDevSources $Profile $Profiles $Root $HistoricalDirectory
        $verified = @(& $python.Source @verifyArgs)
        if ($LASTEXITCODE -ne 0 -or $verified.Count -ne 1 -or $verified[0] -cne $initial) { throw 'DEV demo source verification failed after reconciliation.' }
    }
    Assert-DemoContainerSource
    if ((Get-AydraStartupInputs $Repo $Root) -cne $initial) { throw 'Sources changed before demo execution.' }
    if ($createDemoConfig) {
        # Persist only after the read-only probe accepts this identity and all
        # existing A9 source checks pass. Never replace existing credentials.
        Write-AydraText $configPath $credentials -New
        $credentialFile = Get-AydraPrivateFile $configPath
        if ([IO.File]::ReadAllText($credentialFile.Path) -cne $credentials) { throw 'Demo configuration verification failed.' }
        Write-Host 'DEV demo credentials created locally. Save them in your password manager.' -ForegroundColor Green
        Write-Host ('Demo email    : ' + $generatedEmail)
        Write-Host ('Demo password : ' + $generatedPassword)
        Write-Host 'Fixed DEV demo password. Never reuse it outside local DEV.' -ForegroundColor Yellow
        $generatedPassword = $null
    }
    Write-Host 'Initializing DEV demonstration shops (normal tenant provisioning; no real email).' -ForegroundColor Cyan
    # No secret on command line or Git. Private local configuration is sent on stdin.
    $result = Invoke-AydraCompose -Profile $Profile -Arguments (@('exec','-T') + $demoEnv + @('-e','AYDRA_DEMO_MODE=auto') + $command) -InputText $credentials -Timeout 1800 -Interactive
    # Interactive execution does not capture stdout, so independently read the central receipt.
    if ((Get-AydraStartupInputs $Repo $Root) -cne $initial) { throw 'Sources changed during demo execution.' }
    $final = Invoke-AydraCompose -Profile $Profile -Arguments (@('exec','-T') + $demoEnv + @('-e','AYDRA_DEMO_MODE=probe') + $command) -InputText $credentials -Timeout 120
    if ($final -notmatch '\[PASS\] DEMO_ALREADY_INITIALIZED') { throw 'DEV demo completion receipt missing; data retained.' }
    Write-Host '[PASS] DEV_DEMO_STARTUP_COMPLETED' -ForegroundColor Green
}

function Invoke-AydraStableStorefrontDemo($Profile,[string]$Root,$Profiles,[string]$HistoricalDirectory) {
    if ($Profile.Mode -cne 'stable' -or -not $Profile.Initialized) {
        throw 'STABLE demo requires a verified local immutable release profile.'
    }
    if ($null -eq $Profile.Manifest) { throw 'STABLE release manifest missing.' }
    $releaseSha = [string]$Profile.Manifest.sha
    if ($releaseSha -cnotmatch '^[0-9a-f]{40}$') { throw 'STABLE release SHA invalid.' }
    $expectedComposeDirectory = Join-Path $Profile.Directory ('release-'+$releaseSha)
    if ($Profile.ComposeDirectory -cne $expectedComposeDirectory) { throw 'STABLE compose directory is not pinned to the verified release SHA.' }
    Assert-AydraProfileSet $Profiles (Get-AydraInventory) $HistoricalDirectory
    Get-AydraImageSet $Profile

    $configPath = Join-Path $Profile.Directory 'storefront-demo.json'
    $createDemoConfig = -not (Test-Path -LiteralPath $configPath)
    $generatedPassword = $null
    if ($createDemoConfig) {
        $generatedPassword = New-AydraRandom -Base64
        $hashCode = 'echo password_hash(stream_get_contents(STDIN), PASSWORD_BCRYPT, ["cost" => 12]);'
        $passwordHash = (Invoke-AydraCompose -Profile $Profile -Arguments @('exec','-T','provisioning','php','-r',$hashCode) -InputText $generatedPassword -Timeout 60).Trim()
        if ($passwordHash -cnotmatch '^\$2y\$12\$[./A-Za-z0-9]{53}$') {
            $generatedPassword = $null
            throw 'STABLE local demo credential preparation failed.'
        }
        $credentials = [ordered]@{email='merchant+stable@example.test';password_hash=$passwordHash} | ConvertTo-Json -Compress
        $passwordHash = $null
    } else {
        $credentialFile = Get-AydraPrivateFile $configPath
        $credentials = [IO.File]::ReadAllText($credentialFile.Path)
        if ($credentials.Length -gt 4096) { throw 'Invalid private STABLE demo configuration.' }
    }

    $command = @('provisioning','/usr/local/bin/aydra-with-secrets','php','artisan','db:seed','--class=Database\Seeders\Central\LocalStorefrontDemoSeeder','--no-interaction')
    $demoEnv = @('-e','MAIL_MAILER=array','-e','AYDRA_GMAIL_SMTP=0','-e','MAIL_URL=','-e',"AYDRA_STABLE_LOCAL_RELEASE_SHA=$releaseSha")
    $probe = Invoke-AydraCompose -Profile $Profile -Arguments (@('exec','-T') + $demoEnv + @('-e','AYDRA_DEMO_MODE=stable-local-probe') + $command) -InputText $credentials -Timeout 120
    if ($probe -match '\[PASS\] DEMO_ALREADY_INITIALIZED') {
        $generatedPassword = $null
        Write-Host '[PASS] STABLE_LOCAL_DEMO_ALREADY_INITIALIZED' -ForegroundColor Green
        return
    }
    if ($probe -match '\[SKIP\] DEMO_ACCOUNT_ARCHIVED') { $generatedPassword = $null; Write-Warning 'STABLE demo skipped: configured account is archived; no account changed.'; return }
    if ($probe -match '\[SKIP\] DEMO_ACCOUNT_CONFLICT') { $generatedPassword = $null; Write-Warning 'STABLE demo skipped: configured account conflicts with the reserved demo identity; no account changed.'; return }
    if ($probe -notmatch '\[INFO\] DEMO_PENDING') { throw 'Invalid read-only STABLE demo probe.' }

    if ($createDemoConfig) {
        Write-AydraText $configPath $credentials -New
        $credentialFile = Get-AydraPrivateFile $configPath
        if ([IO.File]::ReadAllText($credentialFile.Path) -cne $credentials) { throw 'STABLE demo configuration verification failed.' }
        Write-Host 'STABLE local demo credentials created in the private profile.' -ForegroundColor Green
        Write-Host 'Demo email    : merchant+stable@example.test'
        Write-Host ('Demo password : '+$generatedPassword)
        Write-Host 'Save this local-only password in your password manager.' -ForegroundColor Yellow
        $generatedPassword = $null
    }

    Write-Host 'Initializing STABLE local demonstration shops (isolated profile; no real email).' -ForegroundColor Cyan
    Invoke-AydraCompose -Profile $Profile -Arguments (@('exec','-T') + $demoEnv + @('-e','AYDRA_DEMO_MODE=stable-local-auto') + $command) -InputText $credentials -Timeout 1800 -Interactive
    $final = Invoke-AydraCompose -Profile $Profile -Arguments (@('exec','-T') + $demoEnv + @('-e','AYDRA_DEMO_MODE=stable-local-probe') + $command) -InputText $credentials -Timeout 120
    if ($final -notmatch '\[PASS\] DEMO_ALREADY_INITIALIZED') { throw 'STABLE local demo completion receipt missing; data retained.' }
    Write-Host '[PASS] STABLE_LOCAL_DEMO_STARTUP_COMPLETED' -ForegroundColor Green
}

# Exact local Landing Pages migration lifecycle. A7/A9 remain independent.
function Get-AydraLocalLandingArgs($Profile) {
    if ($Profile.Mode -cnotin @('dev','stable') -or -not $Profile.Initialized) { throw 'Verified local profile required.' }
    $argsList = @('exec','-T')
    if ($Profile.Mode -ceq 'stable') {
        $sha = [string]$Profile.Manifest.sha
        if ($sha -cnotmatch '^[0-9a-f]{40}$' -or $Profile.ComposeDirectory -cne (Join-Path $Profile.Directory ('release-'+$sha))) { throw 'Pinned STABLE release required.' }
        $argsList += @('-e', "AYDRA_STABLE_LOCAL_RELEASE_SHA=$sha")
    }
    return $argsList
}

function Invoke-AydraLocalLandingUpgrade($Profile,[string]$Root,[string]$Repo,$StartupProof,$Profiles,[string]$HistoricalDirectory) {
    $marker = Join-Path $Root ('local-landing-'+$Profile.Mode+'-incomplete.json')
    if (Test-Path -LiteralPath $marker) { throw 'Previous Landing Pages deployment incomplete; backup retained. Inspect before retry.' }
    $base = @(Get-AydraLocalLandingArgs $Profile)
    $artisan = @('provisioning','/usr/local/bin/aydra-with-secrets','php','artisan')
    $command = @('aydra:local-landing-upgrade','--no-ansi','--no-interaction')
    if ($Profile.Mode -ceq 'dev') {
        Assert-AydraStartupProof $StartupProof $Root $Repo
        $sources = [ordered]@{
            'provisioning' = @('app/Console/Commands/Central/LocalLandingUpgrade.php',
                'app/Services/Tenant/Storefront/LandingPageManager.php',
                'app/Services/Tenant/Storefront/LandingPageMarkup.php',
                'app/Services/Tenant/Storefront/LandingPageTemplates.php',
                'app/Services/Tenant/Authorization/TenantQuotaService.php',
                'app/Models/Central/Features/Feature.php',
                'database/migrations/tenant/2026_12_21_140000_allow_multiple_landing_pages_per_product.php')
            'php-fpm' = @('app/Http/Controllers/Storefront/LandingPageController.php',
                'app/Http/Controllers/Storefront/StorefrontController.php',
                'app/Http/Controllers/Tenant/Admin/Storefront/LandingPageController.php',
                'app/Http/Requests/Tenant/Storefront/StoreLandingPageImageRequest.php',
                'app/Services/Tenant/Storefront/LandingPageManager.php',
                'app/Services/Tenant/Storefront/LandingPageMarkup.php',
                'app/Services/Tenant/Storefront/LandingPagePresenter.php',
                'app/Services/Tenant/Storefront/LandingPageTemplates.php',
                'app/Services/Tenant/Storefront/OrderFormPreparation.php',
                'app/Services/Tenant/Storefront/PublicCatalog.php',
                'app/Services/Tenant/Authorization/TenantQuotaService.php',
                'app/Models/Central/Features/Feature.php',
                'resources/views/storefront/components/order-preparation.blade.php',
                'resources/views/storefront/landing-pages/show.blade.php',
                'resources/views/tenant/pages/admin/content-pages/create.blade.php',
                'resources/views/tenant/pages/admin/content-pages/edit.blade.php',
                'resources/views/tenant/pages/admin/content-pages/ai-guide.blade.php',
                'resources/views/tenant/pages/admin/content-pages/image-library.blade.php',
                'resources/views/tenant/pages/admin/content-pages/index.blade.php',
                'routes/tenant/admin/content-pages.php')
            'vite' = @('resources/js/storefront/product-selection.js',
                'resources/views/storefront/components/order-preparation.blade.php',
                'resources/views/storefront/landing-pages/show.blade.php',
                'resources/views/tenant/pages/admin/content-pages/create.blade.php',
                'resources/views/tenant/pages/admin/content-pages/edit.blade.php',
                'resources/views/tenant/pages/admin/content-pages/ai-guide.blade.php',
                'resources/views/tenant/pages/admin/content-pages/image-library.blade.php',
                'resources/views/tenant/pages/admin/content-pages/index.blade.php')
        }
        function Test-CurrentLandingSources {
            foreach ($service in $sources.Keys) {
                $paths = @($sources[$service])
                $containerPaths = @($paths | ForEach-Object { '/app/'+$_ })
                $hashArgs = @('exec','-T',$service,'sh','-c','for p do if [ -f "$p" ]; then sha256sum "$p"; else printf "%s\n" MISSING; fi; done','sh') + $containerPaths
                $actual = @((Invoke-AydraCompose -Profile $Profile -Arguments $hashArgs -Timeout 90).Trim() -split "\r?\n")
                if ($actual.Count -ne $paths.Count) { return $false }
                for ($i = 0; $i -lt $paths.Count; $i++) {
                    $expectedHash = (Get-FileHash -LiteralPath (Join-Path $Repo $paths[$i]) -Algorithm SHA256).Hash.ToLowerInvariant()
                    $pattern = '^'+$expectedHash+'\s+'+[regex]::Escape($containerPaths[$i])+'$'
                    if ($actual[$i] -cnotmatch $pattern) { return $false }
                }
            }
            return $true
        }
        if (-not (Test-CurrentLandingSources)) {
            if (-not $Profiles) { throw 'DEV source reconciliation requires the verified profile set.' }
            Write-Host 'Landing application sources changed; controlled DEV reconciliation.' -ForegroundColor Yellow
            Repair-AydraDevSources $Profile $Profiles $Root $HistoricalDirectory | Out-Host
            Assert-AydraStartupProof $StartupProof $Root $Repo
            if (-not (Test-CurrentLandingSources)) { throw 'DEV Landing application does not match reviewed working-tree source.' }
        }
        Write-Host '[PASS] LOCAL_LANDING_SOURCES_READY' -ForegroundColor Green
    } else { Get-AydraImageSet $Profile | Out-Host }
    $catalog = Invoke-AydraCompose -Profile $Profile -Arguments ($base+$artisan+@('list','--raw','--no-ansi')) -Timeout 90
    if ($catalog -notmatch '(?m)^aydra:local-landing-upgrade\s') {
        if ($Profile.Mode -ceq 'stable') {
            Write-Warning 'STABLE published image does not contain the local Landing Pages upgrade yet; existing release retained.'
            return $false
        }
        throw 'DEV application image missing the reviewed Landing Pages command.'
    }
    $raw = Invoke-AydraCompose -Profile $Profile -Arguments ($base+$artisan+$command) -Timeout 180
    $plan = $raw | ConvertFrom-Json -ErrorAction Stop
    if ($plan.version -ne 1 -or $plan.server -cnotmatch '^[a-f0-9-]{36}$' -or $plan.digest -cnotmatch '^[a-f0-9]{64}$' -or $null -eq $plan.pending -or [int]$plan.pending -lt 0 -or ($Profile.Mode -ceq 'dev' -and $plan.manual_required -isnot [bool]) -or ($null -ne $plan.manual_required -and $plan.manual_required -isnot [bool])) { throw 'Invalid local Landing Pages deployment plan.' }
    if ($plan.manual_required) {
        if ($Profile.Mode -cne 'dev') { throw 'Tenant migrations outside the reviewed Landing Pages scope require manual deployment.' }
        Write-Warning 'Tenant migrations require manual deployment. Landing auto-upgrade and demo initialization are deferred; use Admin > Déploiements.'
        return $false
    }
    if ([int]$plan.pending -eq 0) {
        Write-Host '[PASS] LOCAL_LANDING_SCHEMA_READY' -ForegroundColor Green
        return $true
    }
    Write-Host ("Landing Pages: "+$plan.pending+" boutique(s) require the two reviewed tenant migrations. Creating cold backup.") -ForegroundColor Cyan
    Stop-AydraProfile $Profile
    $backup = Backup-AydraProfile $Profile
    Assert-AydraBackupIntegrity -Profile $Profile -BackupDirectory $backup
    if ($Profile.Mode -ceq 'dev') { Assert-AydraStartupProof $StartupProof $Root $Repo }
    $intent = [ordered]@{version=1;mode=$Profile.Mode;server=$plan.server;digest=$plan.digest;backup=$backup;created_at=[DateTime]::UtcNow.ToString('o')}
    # The marker is created only after a checked backup. Any failure retains it and the backup.
    Write-AydraText $marker ($intent | ConvertTo-Json -Compress) -New
    if ($Profile.Mode -ceq 'dev') { Start-AydraProfile -Profile $Profile -StartupProof $StartupProof | Out-Host }
    else { Start-AydraProfile -Profile $Profile | Out-Host }
    $fresh = (Invoke-AydraCompose -Profile $Profile -Arguments ($base+$artisan+$command) -Timeout 180) | ConvertFrom-Json -ErrorAction Stop
    if ($fresh.server -cne $plan.server -or $fresh.digest -cne $plan.digest -or $fresh.pending -ne $plan.pending) { throw 'Migration plan changed after backup; no deployment started.' }
    $result = Invoke-AydraCompose -Profile $Profile -Arguments ($base+@('-e','AYDRA_LOCAL_LANDING_BACKUP_VERIFIED=1')+$artisan+$command+@('--apply',('--server='+$plan.server),('--digest='+$plan.digest))) -Timeout 3600
    Write-Host $result
    if ($result -notmatch '\[PASS\] LOCAL_LANDING_UPGRADE_COMPLETE') { throw 'Landing migration receipt missing; marker retained.' }
    $final = (Invoke-AydraCompose -Profile $Profile -Arguments ($base+$artisan+$command) -Timeout 180) | ConvertFrom-Json -ErrorAction Stop
    if ($final.pending -ne 0 -or $final.server -cne $plan.server) { throw 'Final tenant migration inventory failed; backup retained.' }
    Assert-AydraBackupIntegrity -Profile $Profile -BackupDirectory $backup
    $null = Get-AydraPrivateFile $marker
    Remove-Item -LiteralPath $marker -ErrorAction Stop
    Write-Host '[PASS] LOCAL_LANDING_SCHEMA_READY' -ForegroundColor Green
    return $true
}

# Windows PowerShell 5.1 may emit a JSON root array as one pipeline object.
# Assign it first, then explicitly enumerate entries; [] must mean zero URLs.
function ConvertFrom-AydraLandingLinks([string]$Json) {
    if ([string]::IsNullOrWhiteSpace($Json) -or -not $Json.Trim().StartsWith('[')) { throw 'Invalid Landing URL inventory.' }
    $decoded = ConvertFrom-Json -InputObject $Json -ErrorAction Stop
    foreach ($entry in $decoded) {
        if ($null -eq $entry -or $entry -isnot [pscustomobject]) { throw 'Invalid Landing URL entry.' }
        $entry
    }
}

function Test-AydraLocalLandingLinks($Profile) {
    $base = @(Get-AydraLocalLandingArgs $Profile)
    $raw = Invoke-AydraCompose -Profile $Profile -Arguments ($base+@('provisioning','/usr/local/bin/aydra-with-secrets','php','artisan','aydra:local-landing-upgrade','--links','--no-ansi','--no-interaction')) -Timeout 120
    $links = @(ConvertFrom-AydraLandingLinks $raw)
    if ($links.Count -eq 0) { Write-Warning '[SKIP] No matching demo Landing Pages to verify; existing content retained.'; return }
    $port = [int]$Profile.Port
    $expectedDomain = if ($Profile.Mode -ceq 'dev') {'aydra-dev.localhost'} else {'aydra.localhost'}
    $curl = Get-Command curl.exe -CommandType Application -ErrorAction Stop | Select-Object -First 1
    $passed = 0
    foreach ($link in $links) {
        if ($link.host -cnotmatch ('^demo-(atlas|nova)\.'+[regex]::Escape($expectedDomain)+'$') -or $link.slug -cnotmatch '^[a-z0-9]+(?:-[a-z0-9]+)*$' -or $link.status -notin @(200,404)) { throw 'Invalid fixture URL.' }
        $url = 'http://{0}:{1}/pages/{2}' -f $link.host,$port,$link.slug
        $resolve = '{0}:{1}:127.0.0.1' -f $link.host,$port
        $target = if ($link.status -eq 200) { $url+'?utm_source=aydra-smoke&fbclid=aydra-local' } else { $url }
        $temporary = [IO.Path]::GetTempFileName()
        try {
            $code = & $curl.Source --noproxy '*' --resolve $resolve --connect-timeout 5 --max-time 20 --max-filesize 10485760 -sS -o $temporary -w '%{http_code}' $target
            if ($LASTEXITCODE -ne 0 -or "$code" -cne [string]$link.status) {
                Write-Warning ("[FAIL] Landing HTTP "+$url+" expected "+$link.status+" got "+$code)
                continue
            }
            if ($link.status -eq 200) {
                $html = [IO.File]::ReadAllText($temporary)
                if ($html -cnotmatch '<main[^>]*data-landing-page' -or $html -cnotmatch 'id="aydra-order-form"' -or [regex]::Matches($html,'<section[^>]*\sdata-order-preparation(?:\s|>)').Count -ne 1 -or $html -cnotmatch '<button[^>]*\sdisabled\s+data-order-submit' -or $html -cnotmatch '\sdata-stock-status(?:\s|>)') {
                    Write-Warning ("[FAIL] Landing independent order form "+$url+"; current release may not contain this correction.")
                    continue
                }
            }
        } finally { [IO.File]::Delete($temporary) }
        $passed++
        Write-Host ("[PASS] HTTP "+$code+" "+$url) -ForegroundColor Green
    }
    if ($passed -ne $links.Count) { Write-Warning ("Landing HTTP checks: "+$passed+"/"+$links.Count+"; check public access.") }
    else {
        $public = @($links | Where-Object { $_.status -eq 200 }).Count
        if ($public -eq 0) { Write-Warning 'No published demo Landing Pages currently eligible for public access.' }
        Write-Host ("[PASS] LANDING_PUBLIC_HTTP_CHECKS "+$passed+"/"+$links.Count+" (public: "+$public+", restricted: "+($links.Count-$public)+")") -ForegroundColor Green
    }
}
