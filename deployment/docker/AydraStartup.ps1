#Requires -Version 5.1
# A9 startup runs under the existing launcher's operation lock. No nested launcher.
function Get-AydraStartupInputs([string]$Repo,[string]$Root,[string]$Server) {
    $python = Get-Command python.exe -CommandType Application -ErrorAction Stop | Select-Object -First 1
    $argsList = @('-B',(Join-Path $Repo 'deployment/docker/AydraStartup.py'),'--repo',$Repo)
    if ($Root) { $argsList += @('--root',$Root) }
    if ($Server) { $argsList += @('--server',$Server) }
    if ($Root -and $script:AydraSyncRecoveryHash) { $argsList += @('--sync-recovery-sha',$script:AydraSyncRecoveryHash) }
    $result = @(& $python.Source @argsList)
    if ($LASTEXITCODE -ne 0 -or $result.Count -ne 1 -or $result[0] -cnotmatch '^[0-9a-f]{64}$') { throw 'A9 startup checks refused. Review sources or recover-maintenance.' }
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
function Invoke-AydraOptionalDemoReadOnly($Profile,[string]$Root,[string]$Repo,[string]$Expected,[scriptblock]$Action,[switch]$Manual) {
    try {
        $output = & $Action
        return [pscustomobject]@{available=$true;output=$output}
    } catch {
        if ($Manual) { throw }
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
    $expected = (Get-FileHash -LiteralPath $sourcePath -Algorithm SHA256).Hash.ToLowerInvariant()
    function Assert-DemoContainerSource {
        $proof = (Invoke-AydraCompose -Profile $Profile -Arguments @('exec','-T','provisioning','sha256sum','/app/database/seeders/Central/LocalStorefrontDemoSeeder.php')).Trim()
        if ($proof -cnotmatch ('^'+$expected+'\s+/app/database/seeders/Central/LocalStorefrontDemoSeeder\.php$')) { throw 'DEV demo seeder does not match reviewed source.' }
    }
    $sourceResult = Invoke-AydraOptionalDemoReadOnly -Profile $Profile -Root $Root -Repo $Repo -Expected $initial -Manual:$Manual -Action {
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
    $probeResult = Invoke-AydraOptionalDemoReadOnly -Profile $Profile -Root $Root -Repo $Repo -Expected $initial -Manual:$Manual -Action {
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
