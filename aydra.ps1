#Requires -Version 5.1
[CmdletBinding()]
param(
    [Parameter(Position=0)][ValidateSet('install','uninstall','dev','stable','test','status','stop','validate','backup','recover-dev','recover-maintenance','smtp','plan','maintain','help')][string]$Command='help',
    [Parameter(Position=1)][ValidateSet('dev','stable','all')][string]$Mode,
    [ValidateRange(0,65535)][int]$StablePort=0,
    [string]$HistoricalDirectory,
    [switch]$NoWatch,
    [string[]]$TestFiles,
    [switch]$Prepare,
    [switch]$ApproveDataChanges,
    [switch]$RecordDataSnapshot,
    [switch]$Rehearse,
    [switch]$Apply,
    [switch]$SeedCountry,
    [switch]$SeedAdditive,
    [switch]$SeedPending,
    [switch]$FreePlanUpgrade,
    [switch]$Finalize,
    [switch]$Manual,
    [switch]$NoDemo
)
$ErrorActionPreference='Stop'
$script:AydraRepo=$PSScriptRoot
$script:AydraSyncRecoveryHash=$null
$dockerDir=Join-Path $PSScriptRoot 'deployment/docker'
. (Join-Path $dockerDir 'AydraIsolation.ps1')
. (Join-Path $dockerDir 'AydraRuntime.ps1')
. (Join-Path $dockerDir 'AydraProfiles.ps1')
. (Join-Path $dockerDir 'AydraOperations.ps1')
. (Join-Path $dockerDir 'AydraDevSession.ps1')
$root=Join-Path ([Environment]::GetFolderPath('LocalApplicationData')) 'AydraDocker'
$lock=$null
$stableSessionLock=$null
$devStopEvent=$null
$takeoverApproved=$false

function Wait-AydraOperationLock {
    param([string]$Path)

    $waiting = $false

    while ($true) {
        try {
            return [IO.File]::Open(
                $Path,
                [IO.FileMode]::OpenOrCreate,
                [IO.FileAccess]::ReadWrite,
                [IO.FileShare]::None
            )
        } catch [IO.IOException] {

            $code = $_.Exception.HResult -band 65535

            if ($code -notin @(32,33)) {
                throw
            }

            if (-not $waiting) {
                Write-Host 'Another operation is active. Waiting for safe shutdown.' -ForegroundColor Yellow
                $waiting = $true
            }

            Start-Sleep -Milliseconds 500
        }
    }
}

try {
    if ($Command -eq 'help') {
        @'
AYDRA (local Docker Desktop Linux)
  .\aydra.ps1 install dev [-HistoricalDirectory <actual historical secret folder>]
  .\aydra.ps1 dev [-NoWatch] [-Manual] [-NoDemo]  # A9 guarded central migrations, reviewed seeders + DEV demo
  .\aydra.ps1 install stable [-StablePort 18083]
  .\aydra.ps1 stable [-StablePort 18083]
  # STABLE checks for updates automatically.
  .\aydra.ps1 test
  .\aydra.ps1 status
  .\aydra.ps1 stop dev|stable|all
  .\aydra.ps1 uninstall dev|stable
  .\aydra.ps1 validate
  .\aydra.ps1 backup dev
  .\aydra.ps1 recover-dev
  .\aydra.ps1 recover-maintenance [-Finalize]
  .\aydra.ps1 smtp dev
  .\aydra.ps1 plan dev
  .\aydra.ps1 plan dev -Prepare
  .\aydra.ps1 maintain dev [-Rehearse|-Apply] [-SeedCountry|-SeedAdditive|-SeedPending|-FreePlanUpgrade]
DEV sync requires Python 3.10+ and runs in the foreground.
Ctrl+C requests graceful shutdown of the active DEV or STABLE session.
-NoWatch starts the stack without synchronization.
-Manual keeps explicit review and demo confirmation. -NoDemo skips demo fixtures.
Stable updates with a changed database fingerprint are blocked pending a reviewed migration plan.
'@ | Write-Host
        return
    }
    if ($Mode -and $Command -notin @('install','uninstall','stop','backup','smtp','plan','maintain')) { throw 'Mode parameter not valid for this command.' }
    if (($Manual -or $NoDemo) -and $Command -cne 'dev' -and -not ($Command -ceq 'install' -and (-not $Mode -or $Mode -ceq 'dev'))) { throw 'Manual/NoDemo switches are DEV-only.' }
    if (($Rehearse -or $Apply -or $SeedCountry -or $SeedAdditive -or $SeedPending -or $FreePlanUpgrade) -and $Command -cne 'maintain') { throw 'Maintenance switches require maintain dev.' }
    if ($Finalize -and $Command -cne 'recover-maintenance') { throw 'Finalize requires recover-maintenance.' }
    if ($FreePlanUpgrade -and ($SeedCountry -or $SeedAdditive -or $SeedPending)) { throw 'Free plan maintenance must run separately.' }
    if (($SeedAdditive -and ($SeedCountry -or $SeedPending)) -or ($SeedPending -and $SeedCountry)) { throw 'Select only one seeding mode.' }
    if ($Command -ceq 'maintain' -and ($Mode -cne 'dev' -or $StablePort -or $NoWatch -or $TestFiles -or $Prepare -or $ApproveDataChanges -or $RecordDataSnapshot -or ($Rehearse -and $Apply))) { throw 'Invalid maintenance arguments.' }
    if ($RecordDataSnapshot -and ($Command -ne 'plan' -or $Mode -ne 'dev' -or -not $Prepare -or $ApproveDataChanges)) { throw 'RecordDataSnapshot requires plan dev -Prepare without ApproveDataChanges.' }
    if ($ApproveDataChanges -and ($Command -ne 'plan' -or $Mode -ne 'dev' -or -not $Prepare)) { throw 'ApproveDataChanges requires plan dev -Prepare.' }
    if ($Prepare -and $Command -ne 'plan') { throw 'Prepare requires plan dev.' }
    if ($Command -eq 'plan') {
        if ($Mode -ne 'dev' -or $StablePort -or $NoWatch -or $TestFiles) { throw 'Invalid DEV plan arguments.' }
        . (Join-Path $dockerDir 'AydraDevPlan.ps1')
        Invoke-AydraDevPlan -Root $root -Repo $PSScriptRoot -HistoricalDirectory $HistoricalDirectory -Prepare:$Prepare -ApproveDataChanges:$ApproveDataChanges -RecordDataSnapshot:$RecordDataSnapshot
        return
    }
    if ($StablePort -and -not ($Command -eq 'stable' -or ($Command -eq 'install' -and $Mode -eq 'stable'))) {
        throw 'StablePort requires stable or install stable.'
    }
    # AYDRA local Docker recovery v1: before any database operation.
    if ($Command -eq 'dev') {
        $dockerHealthPython = Get-Command python.exe -CommandType Application -ErrorAction Stop | Select-Object -First 1
        $dockerHealthScript = Join-Path $dockerDir 'AydraDockerAutoRecovery.py'
        & $dockerHealthPython.Source -B $dockerHealthScript --ensure --repo $PSScriptRoot | Out-Host
        $dockerHealthCode = $LASTEXITCODE
        if ($dockerHealthCode -notin @(0,10)) { throw 'Docker Desktop recovery refused or failed. No database maintenance started.' }
        try {
            Assert-AydraEngine
            $inventory=Get-AydraInventory
        } catch {
            # Retry only the read-only initial engine and inventory checks.
            # Never replay a Docker mutating command or an interrupted seeder.
            if ($dockerHealthCode -eq 10 -or $_.Exception.Message -notmatch '^Docker command (timed out|failed)') { throw }
            Write-Host 'DEV Docker preflight interrupted; rechecking the local engine once.' -ForegroundColor Yellow
            & $dockerHealthPython.Source -B $dockerHealthScript --ensure --repo $PSScriptRoot | Out-Host
            if ($LASTEXITCODE -notin @(0,10)) { throw 'Docker Desktop recovery failed. No database maintenance started.' }
            Assert-AydraEngine
            $inventory=Get-AydraInventory
        }
    } else {
        Assert-AydraEngine
        $inventory=Get-AydraInventory
    }
    if ($Command -eq 'status') {
        foreach ($project in @('aydra-dev','aydra-stable','aydra-final','aydra-tests')) {
            Write-Host "`n=== $project ===" -ForegroundColor Cyan
            if (-not (Test-AydraProjectExists $inventory $project)) { Write-Host 'No resources detected'; continue }
            $lines=Invoke-AydraDocker @('ps','-a','--filter',"label=com.docker.compose.project=$project",'--format','{{.Names}} | {{.Status}} | {{.Ports}}')
            Write-Host $lines.TrimEnd()
        }
        foreach ($m in @('dev','stable')) {

            try {

                $profile = Get-AydraProfile $m $root $PSScriptRoot

                if ($profile) {

                    Write-Host "$m configured URL: $($profile.Url)"

                    if ($profile.Manifest) {

                        Write-Host "Installed release: $($profile.Manifest.sha)"
                        Write-Host "Active volume generation: $($profile.VolumeGeneration)"
                    }
                }

            } catch {

                Write-Warning "$m profile could not be validated. Inspection required."
            }
        }
        Show-AydraDevSyncState $root
        if (Test-Path -LiteralPath (Join-Path $root 'a6-maintenance-incomplete.json')) {
            Write-Warning 'DEV maintenance incomplete. No automatic rollback. Inspect private marker and recorded backup before any restart.'
        }

        if (Test-Path -LiteralPath (Join-Path $root 'stable-update-incomplete.json')) {
            Write-Host 'STABLE update incomplete: recovery required.' -ForegroundColor Yellow
        } else {
            Write-Host 'STABLE update marker: absent.'
        }

        return
    }
    if (-not (Test-Path -LiteralPath $root)) {
        if ($Command -notin @('install','test','stable')) { throw 'No managed installation. Run install dev first.' }
        Set-AydraPrivateDirectory $root
    }
    if ($Command -eq 'recover-dev') {
        Assert-AydraNoMaintenanceIncident $root
        $python=Get-Command python.exe -CommandType Application -ErrorAction Stop | Select-Object -First 1
        & $python.Source (Join-Path $dockerDir 'AydraSyncDev.py') --repo $PSScriptRoot --recover
        if ($LASTEXITCODE -ne 0) { throw 'DEV recovery refused or failed; marker retained.' }
        return
    }
    # Ask before requesting the current launcher to drain its watcher and stop DEV.
    # Never signal other operations or hold operation.lock during the cooperative stop.
    if ($Command -ceq 'dev' -or ($Command -ceq 'maintain' -and $Mode -ceq 'dev') -or ($Command -ceq 'stop' -and $Mode -in @('dev','all'))) {
        $takeover = Request-AydraDevTakeover $root -ExplicitStop:($Command -ceq 'stop')
        if ($takeover -ceq 'cancelled') { return }
        $takeoverApproved = $takeover -ceq 'approved'
    }
    # AYDRA verified stale operation lock recovery v1 (DEV only).
    if ($Command -ceq 'dev') {
        $lockRecoveryPython = Get-Command python.exe -CommandType Application -ErrorAction Stop | Select-Object -First 1
        & $lockRecoveryPython.Source -B (Join-Path $dockerDir 'AydraLockRecovery.py') --recover --repo $PSScriptRoot
        if ($LASTEXITCODE -ne 0) { throw 'DEV operation lock recovery refused. No lock was deleted.' }
    }
    # One official mutating operation at a time, across both profiles.
    $lockPath=Join-Path $root 'operation.lock'
    if (Test-Path -LiteralPath $lockPath) { $null=Get-AydraPrivateFile $lockPath }
    try { $lock=[IO.File]::Open($lockPath,[IO.FileMode]::OpenOrCreate,[IO.FileAccess]::ReadWrite,[IO.FileShare]::None) }
    catch { throw 'Another Aydra operation or Watch session is active. Stop it first.' }
    if ($Command -ceq 'recover-maintenance') {
        if ($NoWatch -or $TestFiles -or $HistoricalDirectory -or $StablePort -or $Prepare -or $ApproveDataChanges -or $RecordDataSnapshot -or $Manual -or $NoDemo) { throw 'Invalid recovery inspection arguments.' }
        Assert-AydraNoDevWatcher $root
        if ($Finalize) {
            . (Join-Path $dockerDir 'AydraDevPlan.ps1')
            . (Join-Path $dockerDir 'AydraMaintenance.ps1')
            Invoke-AydraFinalizeFreePlanMaintenance -Root $root -Repo $PSScriptRoot
            return
        }
        $python=Get-Command python.exe -CommandType Application -ErrorAction Stop | Select-Object -First 1
        & $python.Source -B (Join-Path $dockerDir 'AydraMaintenanceRecovery.py') --root $root
        if ($LASTEXITCODE -ne 0) { throw 'Maintenance inspection refused. Do not remove any marker.' }
        Write-Host 'Read-only inspection. No restart, restoration or marker removal authorized.'
        return
    }
    $requiresStableLock = (
        $Command -eq 'stable' -or
        ($Command -eq 'install' -and $Mode -eq 'stable') -or
        ($Command -eq 'uninstall' -and $Mode -eq 'stable') -or
        ($Command -eq 'backup' -and $Mode -eq 'stable') -or
        ($Command -eq 'stop' -and $Mode -in @('stable','all'))
    )

    if ($requiresStableLock) {

        $stableLockPath = Join-Path $root 'stable-session.lock'

        try {
            $stableSessionLock = [IO.File]::Open(
                $stableLockPath,
                [IO.FileMode]::OpenOrCreate,
                [IO.FileAccess]::ReadWrite,
                [IO.FileShare]::None
            )
        } catch {
            throw 'A STABLE session or operation is active. Use Ctrl+C in its terminal first.'
        }
    }

    if ($TestFiles -and $Command -ne 'test') { throw 'TestFiles requires the test command.' }
    if ($Command -eq 'test') {
        $selectedTests = @()
        foreach ($path in $TestFiles) {
            $relative = $path.Replace('\', '/')
            if ($relative -cnotmatch '^tests/(?:[A-Za-z0-9_-]+/)*[A-Za-z0-9_-]+Test\.php$') { throw 'Invalid test file path.' }
            $current = $PSScriptRoot
            foreach ($segment in $relative.Split('/')) {
                $current = Join-Path $current $segment
                $item = Get-Item -LiteralPath $current -Force -ErrorAction Stop
                if ($item.Attributes -band [IO.FileAttributes]::ReparsePoint) { throw 'Test paths cannot contain links.' }
            }
            if ($item.PSIsContainer) { throw 'Test file must be a file.' }
            $selectedTests += $relative
        }
        $testFile=Join-Path $dockerDir 'compose.tests.yml'
        $vars=Join-Path $root 'test.env'
        if (-not (Test-Path -LiteralPath $vars)) { Write-AydraText $vars "# disposable test configuration`n" -New }
        $null=Get-AydraPrivateFile $vars
        $testArgs=@('compose','-p','aydra-tests','--project-directory',$dockerDir,'--env-file',$vars,'-f',$testFile)
        if ($env:COMPOSE_PROJECT_NAME -and $env:COMPOSE_PROJECT_NAME -cne 'aydra-tests') { throw 'Incompatible COMPOSE_PROJECT_NAME.' }
        $model=(Invoke-AydraDocker ($testArgs+@('config','--format','json','--no-env-resolution'))) | ConvertFrom-Json
        if ($model.name -cne 'aydra-tests' -or $model.services.mysql.network_mode -cne 'none' -or
            $model.services.redis.network_mode -cne 'service:mysql' -or $model.services.tests.network_mode -cne 'service:mysql' -or
            $model.services.tests.environment.APP_ENV -cne 'testing' -or $model.services.tests.environment.DB_DATABASE -cne 'aydra_testing' -or
            $model.services.tests.environment.DB_HOST -cne '127.0.0.1' -or $model.services.tests.environment.REDIS_HOST -cne '127.0.0.1' -or
            $model.services.mysql.volumes -or $model.services.redis.volumes -or $model.services.tests.volumes -or
            $model.services.mysql.ports -or $model.services.redis.ports -or $model.services.tests.ports -or
            '/var/lib/mysql' -notin @($model.services.mysql.tmpfs)) { throw 'Test isolation mismatch.' }
        if ((Invoke-AydraDocker @('ps','-q','--filter','label=com.docker.compose.project=aydra-tests')).Trim()) { throw 'A test session is already running.' }
        Write-Host 'Tests: disposable database and Redis only.' -ForegroundColor Cyan
        Invoke-AydraDocker -Arguments ($testArgs+@('build','tests')) -Timeout 3600 -Interactive
        try {
            Invoke-AydraDocker -Arguments ($testArgs+@('up','-d','--wait','--wait-timeout','240','mysql','redis')) -Timeout 600 -Interactive
            Invoke-AydraDocker -Arguments ($testArgs+@('run','--rm','--no-deps','-T','tests','php','artisan','test','--compact')+$selectedTests) -Timeout 7200 -Interactive
        } finally { $null=Invoke-AydraDocker -Arguments ($testArgs+@('stop','-t','120','mysql','redis')) -Timeout 300 }
        return
    }
    $stableUpdateMarker = Join-Path $root 'stable-update-incomplete.json'

    $stableRecoveryPending = (
        (
            $Command -eq 'stable' -or
            ($Command -eq 'install' -and $Mode -eq 'stable')
        ) -and
        (Test-Path -LiteralPath $stableUpdateMarker)
    )

    $profiles = @(
        foreach ($m in @('dev','stable')) {

            if ($m -eq 'stable' -and $stableRecoveryPending) {

                Write-Host 'STABLE recovery pending: active profile loading deferred.' -ForegroundColor Yellow

                continue
            }

            $p = Get-AydraProfile $m $root $PSScriptRoot

            if ($p) {
                $p
            }
        }
    )
    if ($Command -eq 'dev' -or ($Command -eq 'install' -and (-not $Mode -or $Mode -eq 'dev'))) {
        foreach ($devProfile in @($profiles | Where-Object Mode -eq 'dev')) {
            if ($devProfile.SmtpEnabled) {
                $gmailSecret = Join-Path $devProfile.Directory 'gmail.password'
                if (-not (Test-Path -LiteralPath $gmailSecret -PathType Leaf)) {
                    if ([Console]::IsInputRedirected) { throw 'Une console interactive est nécessaire pour reprendre la configuration SMTP.' }
                    do { $resumeMail = Read-Host 'Secret Gmail absent : 1 configurer, 3 ignorer' } while ($resumeMail -cnotin @('1','3'))
                    if ($resumeMail -ceq '3') {
                        Write-AydraText (Join-Path $devProfile.Directory 'mail-mode.txt') 'array'
                        Write-Warning 'Messagerie ignorée : les e-mails de vérification ne seront pas envoyés.'
                        $profiles = @($profiles | Where-Object Mode -ne 'dev') + @(Get-AydraProfile dev $root $PSScriptRoot)
                        continue
                    }
                }
                Initialize-AydraDevGmailSecret $devProfile.Directory $PSScriptRoot
            }
        }
    }
    if ($Command -eq 'smtp') {
        if ($Mode -cne 'dev') { throw 'La reconfiguration SMTP est actuellement disponible pour DEV uniquement.' }
        $profile = $profiles | Where-Object Mode -eq 'dev'
        if (-not $profile) { throw 'Aucun profil DEV à configurer.' }
        Assert-AydraNoDevWatcher $root
        if ((Invoke-AydraDocker @('ps','-q','--filter','label=com.docker.compose.project=aydra-dev')).Trim()) { throw 'Arrêtez DEV avant de modifier la messagerie.' }
        do {
            $choice = Read-Host 'Messagerie DEV : 1 Gmail, 3 ignorer, 0 retour [0]'
            if ($choice -ceq '') { $choice = '0' }
        } while ($choice -cnotin @('0','1','3'))
        if ($choice -ceq '0') { return }
        do {
            $confirmation = Read-Host 'Confirmer la modification ? (O/N) [N]'
            if ($confirmation -ceq '') { $confirmation = 'N' }
        } while ($confirmation -notin @('O','N'))
        if ($confirmation -ine 'O') { return }
        if ($choice -ceq '1') {
            $existing = Test-Path -LiteralPath (Join-Path $profile.Directory 'gmail.password')
            if ($existing) {
                do { $reuse = Read-Host 'Conserver le mot de passe Gmail existant ? (O/N)' } while ($reuse -notin @('O','N'))
                if ($reuse -ieq 'N') { Initialize-AydraDevGmailSecret $profile.Directory $PSScriptRoot -Replace }
            } else { Initialize-AydraDevGmailSecret $profile.Directory $PSScriptRoot }
        }
        $mailMode = if ($choice -ceq '1') { 'gmail' } else { 'array' }
        Write-AydraText (Join-Path $profile.Directory 'mail-mode.txt') $mailMode
        $profile=Get-AydraProfile dev $root $PSScriptRoot
        Write-AydraInterpolation $profile
        if ($mailMode -ceq 'array') { Write-Warning 'Messagerie ignorée : les e-mails de vérification ne seront pas envoyés.' }
        Write-Host 'Configuration enregistrée. Redémarrez DEV.'
        return
    }
    if ($Command -eq 'uninstall') {
        if ($Mode -cnotin @('dev','stable')) { throw 'Specify uninstall dev or uninstall stable.' }
        if ($Mode -ceq 'dev') { Assert-AydraNoDevWatcher $root; Assert-AydraNoInterruptedSync $root }
        if ($Mode -ceq 'stable' -and (Test-Path -LiteralPath $stableUpdateMarker)) { throw 'STABLE update incomplete; recover before uninstalling.' }
        $profile = @($profiles | Where-Object Mode -eq $Mode)
        if ($profile.Count -ne 1) { throw 'The requested profile is not available.' }
        $profile = $profile[0]
        Assert-AydraManagedEnv $profile
        Assert-AydraVolumeOwners $inventory ('aydra-' + $Mode)
        $model = Get-AydraComposeConfiguration $profile
        Test-AydraComposeStructure -Mode $Mode -Project ('aydra-' + $Mode) -Configuration $model -ExpectedEnvFile $profile.ExpectedEnvFile -ExpectedSecrets $profile.ExpectedSecrets -VolumeGeneration $profile.VolumeGeneration
        $project = 'aydra-' + $Mode
        $services = @('nginx','php-fpm','mysql','redis','horizon','provisioning','scheduler')
        if ($Mode -ceq 'dev') { $services += 'vite' }
        $ids = @((Invoke-AydraDocker @('ps','-a','-q','--no-trunc','--filter',"label=com.docker.compose.project=$project")) -split '\r?\n' | Where-Object { $_ })
        foreach ($id in $ids) {
            if ($id -cnotmatch '^[0-9a-f]{64}$') { throw 'Invalid container identity.' }
            $info = @((Invoke-AydraDocker @('inspect',$id)) | ConvertFrom-Json)[0]
            $service = $info.Config.Labels.'com.docker.compose.service'
            if ($service -cnotin $services -or $info.Name -cne "/$project-$service-1" -or $info.Config.Labels.'com.docker.compose.project' -cne $project) { throw 'Unexpected container; inspect manually before uninstalling.' }
        }
        if ([Console]::IsInputRedirected) { throw 'Interactive confirmation is required.' }
        Write-Host "Uninstall ${project}: stop its services and remove its containers and Compose networks."
        $volumes = @($profile.VolumeNames.Mysql, $profile.VolumeNames.Redis, $profile.VolumeNames.Storage)
        $privateFiles = @($profile.ExpectedEnvFile, $profile.InterpolationFile, (Join-Path $profile.Directory 'profile.json'), (Join-Path $profile.Directory 'initialized.json'), (Join-Path $profile.Directory 'mail-mode.txt'), (Join-Path $profile.Directory 'gmail.password')) + @($profile.ExpectedSecrets.Values)
        foreach ($file in $privateFiles) {
            if (Test-Path -LiteralPath $file) { $null = Get-AydraPrivateFile $file }
        }
        Write-Warning "This permanently deletes $project's active MySQL, Redis and storage volumes, including databases and uploaded files, and its private configuration and keys."
        Write-Host 'Backups, other volume generations and shared images are retained.'
        if ((Read-Host "Type DELETE $project to confirm permanent deletion") -cne "DELETE $project") { Write-Host 'Cancelled.'; return }
        Stop-AydraProfile $profile
        Assert-AydraStoppedDataServices $profile
        Invoke-AydraCompose -Profile $profile -Arguments @('down') -Timeout 300 -Interactive
        foreach ($volume in $volumes) {
            if ($volume -in (Get-AydraInventory).Volumes) {
                $consumers = (Invoke-AydraDocker @('ps','-a','-q','--filter',"volume=$volume")).Trim()
                if ($consumers) { throw 'Volume still in use; deletion stopped.' }
                $null = Invoke-AydraDocker @('volume','rm',$volume)
            }
        }
        foreach ($file in $privateFiles) {
            if (Test-Path -LiteralPath $file) {
                $safeFile = Get-AydraPrivateFile $file
                Remove-Item -LiteralPath $safeFile.Path
            }
        }
        Write-Host 'Active installation removed. Backups and shared images retained.' -ForegroundColor Green
        return
    }
    if ($Command -eq 'stop') {
        if(-not $Mode){throw 'Specify stop dev, stable or all.'}
        if($Mode -in @('dev','all')){Assert-AydraNoDevWatcher $root; Assert-AydraNoMaintenanceIncident $root}
        $targets = @($profiles | Where-Object {$Mode -eq 'all' -or $_.Mode -eq $Mode})
        foreach ($p in $targets) { Stop-AydraProfile $p }
        foreach ($p in $targets) { Assert-AydraStoppedDataServices $p }
        Write-Host 'Requested managed services stopped; data retained.' -ForegroundColor Green
        return
    }
    $historyFile=Join-Path $root 'historical-directory.txt'
    if (-not $HistoricalDirectory -and (Test-Path -LiteralPath $historyFile)) { $HistoricalDirectory=[IO.File]::ReadAllText((Get-AydraPrivateFile $historyFile).Path).Trim() }
    if ((Test-AydraProjectExists $inventory 'aydra-final') -and -not $HistoricalDirectory) { throw 'Historical Aydra exists. Supply -HistoricalDirectory (no migration is performed).' }
    if ($HistoricalDirectory) {
        $HistoricalDirectory=[IO.Path]::GetFullPath($HistoricalDirectory)
        $null=Get-AydraPrivateFile (Join-Path $HistoricalDirectory 'application.env')
    }
    $stableUpdateMarker = Join-Path $root 'stable-update-incomplete.json'

    if (
        ($Command -eq 'stable' -or
        ($Command -eq 'install' -and $Mode -eq 'stable')) -and
        (Test-Path -LiteralPath $stableUpdateMarker)
    ) {
        $transaction = [IO.File]::ReadAllText(
            (Get-AydraPrivateFile $stableUpdateMarker).Path
        ) | ConvertFrom-Json

        if (
            $transaction.schema -ne 1 -or
            $transaction.mode -cne 'stable' -or
            $transaction.previous_sha -cnotmatch '^[0-9a-f]{40}$' -or
            $transaction.candidate_sha -cnotmatch '^[0-9a-f]{40}$'
        ) {
            throw 'Invalid STABLE recovery transaction.'
        }

        if ($transaction.phase -cne 'before_profile_switch') {
            throw 'Candidate may have modified data. Controlled recovery required. Marker retained.'
        }

        $running = (
            Invoke-AydraDocker @(
                'ps',
                '-q',
                '--filter',
                'label=com.docker.compose.project=aydra-stable'
            )
        ).Trim()

        if ($running) {
            throw 'STABLE services still running. Recovery refused.'
        }

        $stableDirectory = Join-Path $root 'stable'

        $backupDirectory = [IO.Path]::GetFullPath(
            [string]$transaction.backup_directory
        )

        if ((Split-Path $backupDirectory -Parent) -ine $stableDirectory) {
            throw 'Invalid recovery backup location.'
        }

        $previousManifestPath = Join-Path $stableDirectory (
            'release-' + $transaction.previous_sha + '\manifest.json'
        )

        $previousManifest = [IO.File]::ReadAllText(
            (Get-AydraPrivateFile $previousManifestPath).Path
        ) | ConvertFrom-Json

        Assert-AydraManifest $previousManifest

        if ($previousManifest.sha -cne $transaction.previous_sha) {
            throw 'Previous release identity mismatch.'
        }

        $previousProfile = [pscustomobject]@{
            Mode = 'stable'
            Directory = $stableDirectory
            Manifest = $previousManifest
        }

        Assert-AydraBackupIntegrity `
            -Profile $previousProfile `
            -BackupDirectory $backupDirectory

        $savedMetadataPath = (
            Get-AydraPrivateFile (
                Join-Path $backupDirectory 'profile.json'
            )
        ).Path

        $savedMetadataText = [IO.File]::ReadAllText(
            $savedMetadataPath
        )

        $savedMetadata = $savedMetadataText | ConvertFrom-Json

        if (
            $savedMetadata.mode -cne 'stable' -or
            $savedMetadata.sha -cne $transaction.previous_sha -or
            $savedMetadata.port -lt 1 -or
            $savedMetadata.port -gt 65535
        ) {
            throw 'Previous profile metadata invalid.'
        }

        $savedGeneration = 'default'

        if ($null -ne $savedMetadata.PSObject.Properties['volume_generation']) {

            if ($savedMetadata.volume_generation -isnot [string]) {
                throw 'Invalid saved volume generation.'
            }

            $savedGeneration = $savedMetadata.volume_generation
        }

        $previousNames = Get-AydraVolumeNames `
            -Mode stable `
            -Generation $savedGeneration

        if ($null -ne $transaction.PSObject.Properties['previous_generation']) {

            if (
                $transaction.previous_generation -isnot [string] -or
                $transaction.previous_generation -cne $savedGeneration
            ) {
                throw 'Previous generation mismatch.'
            }
        }

        if ($null -ne $transaction.PSObject.Properties['candidate_generation']) {

            if (
                $transaction.candidate_generation -isnot [string] -or
                $transaction.candidate_generation -cnotmatch '^[0-9a-f]{8}$' -or
                $transaction.candidate_generation -ceq $savedGeneration
            ) {
                throw 'Invalid candidate generation.'
            }
        }

        $previousProfile | Add-Member `
            -NotePropertyName VolumeGeneration `
            -NotePropertyValue $savedGeneration

        Assert-AydraBackupIntegrity `
            -Profile $previousProfile `
            -BackupDirectory $backupDirectory

        $recoveryInventory = Get-AydraInventory

        Assert-AydraVolumeOwners `
            $recoveryInventory 'aydra-stable'

        foreach ($volume in @(
            $previousNames.Mysql,
            $previousNames.Redis,
            $previousNames.Storage
        )) {

            if ($volume -notin $recoveryInventory.Volumes) {
                throw 'Previous generation is missing. Automatic recovery refused.'
            }

            if ((
                Invoke-AydraDocker @(
                    'ps','-q','--filter',"volume=$volume"
                )
            ).Trim()) {
                throw 'Previous generation still in use.'
            }
        }

        foreach ($recipe in @(
            'compose.final.yml',
            'compose.stable-isolation.yml',
            'compose.stable.yml'
        )) {

            $recipePath = Join-Path $stableDirectory (
                'release-' + $transaction.previous_sha + '\' + $recipe
            )

            $recipePath = (Get-AydraPrivateFile $recipePath).Path

            $hash = (
                Get-FileHash -LiteralPath $recipePath -Algorithm SHA256
            ).Hash.ToLowerInvariant()

            if ($hash -cne $previousManifest.compose.$recipe) {
                throw 'Previous release recipe mismatch.'
            }
        }

        foreach ($name in @(
            'application.env',
            'initialized.json',
            'mysql-app.password',
            'mysql-root.password',
            'mysql-provisioning.password',
            'redis.password'
        )) {

            $currentFile = (
                Get-AydraPrivateFile (
                    Join-Path $stableDirectory $name
                )
            ).Path

            $savedFile = (
                Get-AydraPrivateFile (
                    Join-Path $backupDirectory $name
                )
            ).Path

            if (
                (Get-FileHash $currentFile).Hash -ne
                (Get-FileHash $savedFile).Hash
            ) {
                throw 'Private profile changed since backup. Recovery refused.'
            }
        }

        $metaPath = Join-Path $stableDirectory 'profile.json'

        $null = Get-AydraPrivateFile $metaPath

        Write-AydraText $metaPath $savedMetadataText

        $recoveredProfile = Get-AydraProfile `
            stable $root $PSScriptRoot

        if (
            -not $recoveredProfile.Initialized -or
            $recoveredProfile.Manifest.sha -cne $transaction.previous_sha -or
            $recoveredProfile.VolumeGeneration -cne $savedGeneration
        ) {
            throw 'Recovered profile validation failed.'
        }

        $profiles = @(
            $profiles | Where-Object Mode -ne 'stable'
        ) + @($recoveredProfile)

        $inventory = Get-AydraInventory

        Assert-AydraProfileSet `
            $profiles $inventory $HistoricalDirectory

        Get-AydraImageSet $recoveredProfile

        $null = Get-AydraPrivateFile $stableUpdateMarker

        Remove-Item -LiteralPath $stableUpdateMarker -ErrorAction Stop

        Write-Host 'Previous STABLE profile recovered.' -ForegroundColor Green
        Write-Host 'Persistent volumes retained without modification.'
        Write-Host 'Recovery completed. Run stable again when ready.'

        return
    }

    $autoStableInstall = $false

    if ($Command -eq 'stable') {
        if ([Console]::IsInputRedirected) {
            throw 'An interactive console is required.'
        }

        $existingStable = $profiles | Where-Object Mode -eq 'stable'

        if (-not $existingStable -or -not $existingStable.Initialized) {
            Write-Host 'STABLE is not initialized.' -ForegroundColor Cyan
            Write-Host 'Checking published release before first installation.'

            $autoStableInstall = $true
            $Mode = 'stable'
        } elseif ($StablePort -and $StablePort -ne $existingStable.Port) {
            throw 'Existing stable port cannot be changed automatically.'
        }
    }

    if ($Command -eq 'install' -or $autoStableInstall) {
        if(-not $Mode){$Mode='dev'}
        if($Mode -eq 'all'){throw 'Install one mode at a time.'}
        if($Mode -eq 'dev'){Assert-AydraNoDevWatcher $root; Assert-AydraNoInterruptedSync $root}
        $profile=$profiles | Where-Object Mode -eq $Mode
        if(-not $profile){
            if(Test-AydraProjectExists $inventory "aydra-$Mode"){throw 'Existing unmanaged resources. No install.'}
            $port=if($Mode -eq 'dev'){8080}elseif($StablePort){$StablePort}elseif(Test-AydraProjectExists $inventory 'aydra-final'){18083}else{80}
            if($port -eq 80 -and (Test-AydraProjectExists $inventory 'aydra-final')){throw 'Use temporary stable port while historical resources exist.'}
            $profile=New-AydraProfile $Mode $root $PSScriptRoot $port
            if ($Mode -eq 'dev') {
                if ([Console]::IsInputRedirected) { throw 'Une console interactive est nécessaire pour choisir la messagerie.' }
                do { $mailChoice = Read-Host 'Messagerie DEV : 1 Gmail, 3 ignorer' } while ($mailChoice -cnotin @('1','3'))
                $mailMode = if ($mailChoice -ceq '1') { 'gmail' } else { 'array' }
                Write-AydraText (Join-Path $profile.Directory 'mail-mode.txt') $mailMode -New
                if ($mailMode -ceq 'gmail') { Initialize-AydraDevGmailSecret $profile.Directory $PSScriptRoot }
                else { Write-Warning 'Messagerie ignorée : les e-mails de vérification ne seront pas envoyés.' }
                $profile=Get-AydraProfile $Mode $root $PSScriptRoot
            }
            $profiles+= $profile
        } elseif($StablePort -and $StablePort -ne $profile.Port){throw 'Existing stable port cannot be changed by reinstall.'}
        Assert-AydraProfileSet $profiles $inventory $HistoricalDirectory
        Assert-AydraPorts $profile
        if($HistoricalDirectory){if(Test-Path -LiteralPath $historyFile){$null=Get-AydraPrivateFile $historyFile};Write-AydraText $historyFile $HistoricalDirectory}
        if($profile.Initialized){Write-Host 'Already initialized. No keys, passwords or data changed.' -ForegroundColor Green; return}
        if(Test-AydraProjectExists $inventory "aydra-$Mode"){throw 'Partial initialization detected. Inspect before any retry.'}
        if($Mode -eq 'dev'){Invoke-AydraCompose -Profile $profile -Arguments @('build') -Timeout 3600 -Interactive;Save-AydraDevBuildFingerprint $profile}else{Get-AydraImageSet $profile}
        Invoke-AydraCompose -Profile $profile -Arguments @('up','-d','--wait','--wait-timeout','240','mysql','redis') -Timeout 600 -Interactive
        Initialize-AydraDatabase $profile
        $profile=Get-AydraProfile $Mode $root $PSScriptRoot

        if ($autoStableInstall) {
            $profiles = @(
                $profiles | Where-Object Mode -ne 'stable'
            ) + @($profile)

            $inventory = Get-AydraInventory

            Write-Host 'STABLE initialization complete.' -ForegroundColor Green
        } else {
            Start-AydraProfile -Profile $profile
            if ($Mode -ceq 'dev' -and -not $NoDemo) {
                . (Join-Path $dockerDir 'AydraStartup.ps1')
                try {
                    Invoke-AydraStorefrontDemo -Profile $profile -Root $root -Repo $PSScriptRoot -Profiles $profiles -HistoricalDirectory $HistoricalDirectory -Manual:$Manual
                    Test-AydraLocalLandingLinks $profile
                }
                catch { Stop-AydraProfile $profile; throw }
            }
            Write-Host "Installation complete. Start regular use with .\aydra.ps1 $Mode"
            return
        }
    }
    if($profiles.Count -eq 0){throw 'No profile installed.'}
    Assert-AydraProfileSet $profiles $inventory $HistoricalDirectory
    if($HistoricalDirectory){if(Test-Path -LiteralPath $historyFile){$null=Get-AydraPrivateFile $historyFile};Write-AydraText $historyFile $HistoricalDirectory}
    if($Command -eq 'validate'){Write-Host 'Effective Compose and private profile checks passed. No containers started.' -ForegroundColor Green;return}
    if ($Command -ceq 'maintain') {
        Assert-AydraNoMaintenanceIncident $root
        $dev = @($profiles | Where-Object Mode -ceq 'dev')
        if ($dev.Count -ne 1 -or -not $dev[0].Initialized) { throw 'Initialized DEV profile required.' }
        if (-not (Stop-AydraDevBeforeOperation $dev[0] $root $takeoverApproved)) { return }
        . (Join-Path $dockerDir 'AydraMaintenance.ps1')
        Invoke-AydraMaintenance -Profile $dev[0] -Root $root -Repo $PSScriptRoot -Rehearse:$Rehearse -Apply:$Apply -SeedCountry:$SeedCountry -SeedAdditive:$SeedAdditive -SeedPending:$SeedPending -FreePlanUpgrade:$FreePlanUpgrade
        return
    }
    $selected=if($Command -eq 'backup'){$Mode}else{$Command}
    if($selected -notin @('dev','stable')){throw 'Select one mode.'}
    $profile=$profiles | Where-Object Mode -eq $selected
    if(-not $profile -or -not $profile.Initialized){throw 'Mode is not initialized. Run install first.'}
    if($Command -eq 'backup'){
        if ($Mode -cne 'dev') {
            throw 'Manual backup is available for DEV only. STABLE backups are automatic.'
        }
        if($selected -eq 'dev'){Assert-AydraNoDevWatcher $root; Assert-AydraNoMaintenanceIncident $root}
        if((Read-Host 'Stop this stack and create a private cold backup? Type BACKUP') -cne 'BACKUP'){return}
        Stop-AydraProfile $profile
        $null=Backup-AydraProfile $profile
        Write-Host 'Stack remains stopped. Use its start command after inspection.'
        return
    }
    if ($Command -in @('dev','stable') -and (Test-Path -LiteralPath (Join-Path $root ('local-landing-'+$profile.Mode+'-incomplete.json')))) {
        throw 'Incomplete local Landing Pages deployment. Backup and marker retained; inspect before restarting.'
    }
    $stableAlreadyStarted = $false

    if ($Command -eq 'stable' -and -not $autoStableInstall) {

        Write-Host 'Checking latest validated STABLE release.' -ForegroundColor Cyan

        $new = Get-AydraRelease

        if ($new.sha -ceq $profile.Manifest.sha) {
            Write-Host 'Already on latest published release.' -ForegroundColor Green
        } else {
            Write-Host 'New validated STABLE release available.' -ForegroundColor Cyan
        Write-Host "Installed SHA : $($profile.Manifest.sha)"
        Write-Host "Candidate SHA : $($new.sha)"
        if($new.database_fingerprint -cne $profile.Manifest.database_fingerprint){throw 'Database/seed/config fingerprint changed. Migration review and verified restore required; active release unchanged.'}
        # Stage exact recipes, then prove candidate resolves and pull immutable images before stopping old stack.
        Assert-AydraReleaseAncestry `
            -Previous $profile.Manifest.sha `
            -Candidate $new.sha

        $candidateDir=Save-AydraRelease $new $profile.Directory
        $candidate=$profile.PSObject.Copy();$candidate.Manifest=$new;$candidate.Images=$new.images;$candidate.ComposeDirectory=$candidateDir

        # Database engine recipe changes require separate review.
        if (
            $new.compose.'compose.final.yml' -cne
            $profile.Manifest.compose.'compose.final.yml'
        ) {
            throw 'Base Compose recipe changed. Database engine compatibility review required.'
        }

        $generation = [guid]::NewGuid().ToString('N').Substring(0,8)

        $candidate.VolumeGeneration = $generation

        $candidate.VolumeNames = Get-AydraVolumeNames `
            -Mode stable `
            -Generation $generation

        $currentInventory = Get-AydraInventory

        foreach ($volume in @(
            $candidate.VolumeNames.Mysql,
            $candidate.VolumeNames.Redis,
            $candidate.VolumeNames.Storage
        )) {

            if ($volume -in $currentInventory.Volumes) {
                throw 'Candidate generation already exists.'
            }
        }

        Write-Host "Candidate volume generation: $generation"
        $candidate.InterpolationFile=Join-Path $profile.Directory ('candidate-'+$new.sha+'.env')
        if(Test-Path -LiteralPath $candidate.InterpolationFile){$null=Get-AydraPrivateFile $candidate.InterpolationFile}
        Write-AydraInterpolation $candidate
        $candidateModel=Get-AydraComposeConfiguration $candidate
        Test-AydraComposeStructure -Mode stable -Project aydra-stable -Configuration $candidateModel -ExpectedEnvFile $profile.ExpectedEnvFile -ExpectedSecrets $profile.ExpectedSecrets -VolumeGeneration $candidate.VolumeGeneration
        Get-AydraImageSet $candidate
        if ((Read-Host 'Confirm reviewed compatibility and cold backup. Type UPDATE') -cne 'UPDATE') {
            throw 'STABLE update cancelled. Installed version unchanged.'
        }
        Stop-AydraProfile $profile

        $backupPath = Backup-AydraProfile $profile

        if (-not $backupPath -or
            -not (Test-Path -LiteralPath $backupPath -PathType Container)) {
            throw 'STABLE backup directory unavailable.'
        }

        Assert-AydraBackupIntegrity `
            -Profile $profile `
            -BackupDirectory $backupPath

        $transaction = [ordered]@{
            schema = 1
            mode = 'stable'
            previous_sha = $profile.Manifest.sha
            candidate_sha = $new.sha
            previous_generation = $profile.VolumeGeneration
            candidate_generation = $generation
            backup_directory = $backupPath
            created_at = [DateTime]::UtcNow.ToString('o')
            phase = 'before_profile_switch'
        }

        Write-AydraText $stableUpdateMarker `
            ($transaction | ConvertTo-Json -Depth 5) -New

        Write-Host 'STABLE update recovery marker created.'

        Write-Host 'Preparing independent STABLE data generation.' -ForegroundColor Cyan

        $restoreMetadata = [IO.File]::ReadAllText(
            (Get-AydraPrivateFile (
                Join-Path $backupPath 'restore-metadata.json'
            )).Path
        ) | ConvertFrom-Json

        # Candidate database engines must match the backup.

        foreach ($service in @('mysql','redis')) {

            $imageRef = $candidateModel.services.$service.image

            if (-not $imageRef) {
                throw 'Candidate database image missing.'
            }

            $imageId = (
                Invoke-AydraDocker @(
                    'image','inspect',
                    $imageRef,
                    '--format','{{.Id}}'
                )
            ).Trim()

            if ($imageId -cne $restoreMetadata.engines.$service.image_id) {
                throw 'Candidate database engine differs from backup.'
            }
        }

        $restoration = Restore-AydraBackupToNewVolumes `
            -Profile $profile `
            -BackupDirectory $backupPath `
            -StableGeneration $generation

        $validation = Test-AydraRestoredEngines `
            -Profile $profile `
            -Restoration $restoration

        if (
            -not $validation.Validated -or
            -not $validation.MysqlHealthy -or
            -not $validation.RedisHealthy -or
            -not $validation.GracefulShutdown -or
            $validation.StableGeneration -cne $generation
        ) {
            throw 'Candidate data generation validation failed.'
        }

        $transaction['restoration_token'] = $restoration.Token
        $transaction['tables_checked'] = $validation.TablesChecked
        $transaction['engines_validated'] = $true

        Write-AydraText $stableUpdateMarker `
            ($transaction | ConvertTo-Json -Depth 5)

        $candidateProfiles = @(
            $profiles | Where-Object Mode -ne 'stable'
        ) + @($candidate)

        Assert-AydraProfileSet `
            $candidateProfiles `
            (Get-AydraInventory) `
            $HistoricalDirectory

        Write-Host 'Candidate data generation validated.' -ForegroundColor Green
        Write-Host 'Previous persistent volumes retained.'

        $metaPath=Join-Path $profile.Directory 'profile.json'
        $null=Get-AydraPrivateFile $metaPath
        Write-AydraText $metaPath (@{mode='stable';port=$profile.Port;sha=$new.sha;volume_generation=$generation} | ConvertTo-Json)
        $profile=Get-AydraProfile stable $root $PSScriptRoot

        if (
            $profile.Manifest.sha -cne $new.sha -or
            $profile.VolumeGeneration -cne $generation
        ) {
            throw 'Candidate profile switch failed.'
        }

        Write-AydraInterpolation $profile

        $profiles = @(
            $profiles | Where-Object Mode -ne 'stable'
        ) + @($profile)

        Assert-AydraProfileSet `
            $profiles `
            (Get-AydraInventory) `
            $HistoricalDirectory

        # Once startup is attempted, the candidate can write data.
        # Configuration-only rollback is no longer considered safe.

        $transaction.phase = 'candidate_starting'

        Write-AydraText $stableUpdateMarker `
            ($transaction | ConvertTo-Json -Depth 5)

        Write-Host 'STABLE candidate startup recorded.'
        try {
            Start-AydraProfile -Profile $profile -ValidateCandidate
            $stableAlreadyStarted = $true
        }
        catch {
            Write-Host 'Candidate startup failed. Recovery protection enabled.' -ForegroundColor Red

            try {

                $recoveryProfile = [pscustomobject]@{
                    Mode = 'stable'
                }

                Stop-AydraProfile $recoveryProfile

                $runningStable = (
                    Invoke-AydraDocker @(
                        'ps',
                        '-q',
                        '--filter',
                        'label=com.docker.compose.project=aydra-stable'
                    )
                ).Trim()

                if ($runningStable) {
                    throw 'Some STABLE services are still running.'
                }

                Write-Host 'Failed STABLE services stopped.' -ForegroundColor Yellow

            } catch {

                Write-Host 'Automatic shutdown incomplete. Manual inspection required.' -ForegroundColor Red
            }

            Write-Host 'Recovery marker retained.'
            Write-Host "Previous release: $($transaction.previous_sha)"
            Write-Host "Candidate release: $($transaction.candidate_sha)"
            Write-Host "Verified backup: $backupPath"
            Write-Host 'Previous volumes retained. Candidate data may contain newer writes; automatic rollback refused.'
            throw
        }

        $null = Get-AydraPrivateFile $stableUpdateMarker

        Remove-Item -LiteralPath $stableUpdateMarker -ErrorAction Stop

        Write-Host 'STABLE update completed.' -ForegroundColor Green
        Write-Host "Active generation: $($profile.VolumeGeneration)"
        Write-Host "Previous generation retained: $($transaction.previous_generation)"
        Write-Host "Verified backup: $backupPath"
        }
    }
    if ($Command -eq 'stable') {

        if ([Console]::IsInputRedirected) {
            throw 'An interactive console is required.'
        }

        Get-AydraImageSet $profile

        $previousCtrlMode = [Console]::TreatControlCAsInput

        try {
            [Console]::TreatControlCAsInput = $true

            if (-not $stableAlreadyStarted) {
                Start-AydraProfile -Profile $profile
            }

            . (Join-Path $dockerDir 'AydraStartup.ps1')
            try {
                $landingReady = Invoke-AydraLocalLandingUpgrade -Profile $profile -Root $root -Repo $PSScriptRoot
            } catch { Stop-AydraProfile $profile; throw }
            try {
                Invoke-AydraStableStorefrontDemo -Profile $profile -Root $root -Profiles $profiles -HistoricalDirectory $HistoricalDirectory
                if ($landingReady) { Test-AydraLocalLandingLinks $profile }
            } catch {
                Write-Warning 'STABLE local demo was not completed; the verified STABLE services remain active and data are retained.'
                Write-Warning $_.Exception.Message
            }

            Write-Host ''
            Write-Host 'STABLE session active.' -ForegroundColor Green
            Write-Host 'Ctrl+C requests graceful shutdown.'
            Write-Host 'Local source synchronization disabled.'

            # Keep the STABLE session lock, but allow other
            # authorized operations while STABLE is running.
            $lock.Dispose()
            $lock = $null

            Write-Host 'Global operation lock released.' -ForegroundColor Cyan
            Write-Host 'STABLE session lock retained.'

            $stopRequested = $false

            while (-not $stopRequested) {

                if ([Console]::KeyAvailable) {

                    $key = [Console]::ReadKey($true)

                    if (
                        $key.Key -eq [ConsoleKey]::C -and
                        ($key.Modifiers -band [ConsoleModifiers]::Control)
                    ) {
                        $stopRequested = $true
                    }
                }

                Start-Sleep -Milliseconds 200
            }

            Write-Host 'Graceful STABLE shutdown requested.' `
                -ForegroundColor Yellow

            $lock = Wait-AydraOperationLock $lockPath

            Stop-AydraProfile $profile

            $remaining = (
                Invoke-AydraDocker @(
                    'ps',
                    '-q',
                    '--filter',
                    'label=com.docker.compose.project=aydra-stable'
                )
            ).Trim()

            if ($remaining) {
                throw 'Some STABLE containers are still running.'
            }

            Write-Host 'STABLE stopped. Data retained.' `
                -ForegroundColor Green

        } finally {
            [Console]::TreatControlCAsInput = $previousCtrlMode
        }

        return
    }
    if($Command -eq 'dev'){
        Assert-AydraNoDevWatcher $root
        Assert-AydraNoMaintenanceIncident $root
        if (-not (Stop-AydraDevBeforeOperation $profile $root $takeoverApproved)) { return }
        if(-not $NoWatch){
            $python=Get-Command python.exe -CommandType Application -ErrorAction SilentlyContinue | Select-Object -First 1
            if(-not $python){throw 'Python 3.10+ is required for DEV synchronization. Install Python or use dev -NoWatch.'}
            $syncScript=Join-Path $dockerDir 'AydraSyncDev.py'
            if(-not (Test-Path -LiteralPath $syncScript -PathType Leaf)){throw 'DEV synchronizer missing.'}
            & $python.Source -c 'import sys; sys.exit(0 if sys.version_info >= (3,10) else 1)'
            if($LASTEXITCODE -ne 0){throw 'Python 3.10+ required.'}
        }
        if (-not $NoWatch -and [Console]::IsInputRedirected) {
            throw 'An interactive console is required.'
        }

        # A9: reuse the existing operation lock, never invoke the launcher recursively.
        . (Join-Path $dockerDir 'AydraStartup.ps1')
        # AYDRA A9: retry only a stale source proof, with the normal checks intact.
        for ($a9Attempt = 1; $a9Attempt -le 3; $a9Attempt++) {
            try {
                $recovering = Test-Path -LiteralPath (Join-Path $root 'dev-sync-incomplete.json')
                if ($recovering) {
                    $null = Get-AydraPrivateFile (Join-Path $root 'dev-sync-incomplete.json')
                    $recoveryPython = Get-Command python.exe -CommandType Application -ErrorAction Stop | Select-Object -First 1
                    $digest = @(& $recoveryPython.Source -B (Join-Path $dockerDir 'AydraStartup.py') --root $root --inspect-sync-marker)
                    if ($LASTEXITCODE -ne 0 -or $digest.Count -ne 1 -or $digest[0] -cnotmatch '^[0-9a-f]{64}$') { throw 'DEV recovery marker invalid or data incident unresolved. Marker retained.' }
                    $script:AydraSyncRecoveryHash = $digest[0]
                    Assert-AydraNoInterruptedSync $root
                    Write-Host 'DEV interrupted batch: controlled rebuild; original marker retained until verification.' -ForegroundColor Yellow
                    Stop-AydraProfile $profile
                }
                try {
                    $startupProof = Invoke-AydraStartupMaintenance -Profile $profile -Root $root -Repo $PSScriptRoot -ReadOnly:$recovering -Manual:$Manual
                    Start-AydraProfile -Profile $profile -Build:($recovering -or (Test-AydraDevBuildNeeded $profile)) -StartupProof $startupProof
                } catch {
                    if ($recovering) {
                        Write-Warning 'Recovery failed. Marker retained. Attempting graceful DEV shutdown.'
                        Stop-AydraProfile $profile
                    }
                    throw
                } finally {
                    $script:AydraSyncRecoveryHash = $null
                }
                break
            } catch {
                $a9Failure = $_
                if ($a9Failure.Exception.Message -cne 'A9 source inputs changed; startup/maintenance refused.' -or $Manual) {
                    throw
                }
                Write-Warning 'A9 source proof became stale. Stopping DEV gracefully before a fresh preflight.'
                Stop-AydraProfile $profile
                Assert-AydraNoDevWatcher $root
                Assert-AydraNoMaintenanceIncident $root
                if ($a9Attempt -ge 3) {
                    throw $a9Failure
                }
                Write-Host "A9: fresh preflight attempt $($a9Attempt + 1)/3. Recovery markers remain protected." -ForegroundColor Yellow
                Start-Sleep -Seconds (2 * $a9Attempt)
            }
        }
        $landingReady = $false
        if (-not $recovering) {
            try { $landingReady = Invoke-AydraLocalLandingUpgrade -Profile $profile -Root $root -Repo $PSScriptRoot -StartupProof $startupProof -Profiles $profiles -HistoricalDirectory $HistoricalDirectory }
            catch { Stop-AydraProfile $profile; throw }
        }
        if (-not $NoDemo -and -not $recovering -and $landingReady) {
            try {
                Invoke-AydraStorefrontDemo -Profile $profile -Root $root -Repo $PSScriptRoot -Profiles $profiles -HistoricalDirectory $HistoricalDirectory -Manual:$Manual
                Test-AydraLocalLandingLinks $profile
            }
            catch { Write-Warning 'Demo initialization incomplete; DEV data retained. Use dev -NoDemo to start without fixtures.'; Stop-AydraProfile $profile; throw }
        } elseif (($recovering -or -not $landingReady) -and -not $NoDemo) {
            Write-Host 'Demo initialization deferred until DEV recovery or manual tenant migrations are complete.'
        }
        if(-not $NoWatch){
            # Python acquires operation.lock then dev-watch.lock itself. Never hold the
            # same lock in the parent. An intervening operation causes a fail-closed check.
            $devStopEvent = New-AydraDevStopEvent $root
            $lock.Dispose();$lock=$null
            Write-Host 'DEV session: Ctrl+C or an approved new DEV operation requests graceful shutdown.' -ForegroundColor Cyan
            Write-Host 'Wait for AYDRA SYNC ACTIF. No business operations during backend batches.'

            if ([Console]::IsInputRedirected) {
                throw 'An interactive console is required.'
            }

            # Native event handlers avoid PowerShell runspace callbacks.
            if (-not ('AydraProcessConsoleRelay' -as [type])) {
                Add-Type -TypeDefinition @"
using System;
using System.Diagnostics;

public static class AydraProcessConsoleRelay
{
    public static void Attach(Process process)
    {
        process.OutputDataReceived += OnOutput;
        process.ErrorDataReceived += OnError;
    }

    private static void OnOutput(
        object sender, DataReceivedEventArgs e)
    {
        if (e.Data != null)
            Console.WriteLine(e.Data);
    }

    private static void OnError(
        object sender, DataReceivedEventArgs e)
    {
        if (e.Data != null)
            Console.Error.WriteLine(e.Data);
    }
}
"@
            }

            $reconciliationAttempts = 0
            while ($true) {
            $previousCtrlMode = [Console]::TreatControlCAsInput
            $syncProcess = New-Object Diagnostics.Process
            $started = $false
            $stopRequested = $false

            try {
                [Console]::TreatControlCAsInput = $true

                $start = New-Object Diagnostics.ProcessStartInfo
                $start.FileName = $python.Source

                $syncArguments = @(
                    '-u',
                    $syncScript,
                    '--repo',
                    $PSScriptRoot,
                    '--with-workers',
                    '--managed-stop'
                )
                if ($reconciliationAttempts -gt 0) { $syncArguments += '--expect-clean' }
                $start.Arguments = ($syncArguments | ForEach-Object {
                    ConvertTo-AydraArgument $_
                }) -join ' '

                $start.UseShellExecute = $false
                $start.CreateNoWindow = $true
                $start.RedirectStandardInput = $true
                $start.RedirectStandardOutput = $true
                $start.RedirectStandardError = $true

                $start.EnvironmentVariables['PYTHONIOENCODING'] = 'utf-8'
                $start.StandardOutputEncoding = [Text.Encoding]::UTF8
                $start.StandardErrorEncoding = [Text.Encoding]::UTF8

                $syncProcess.StartInfo = $start

                [AydraProcessConsoleRelay]::Attach($syncProcess)

                if (-not $syncProcess.Start()) {
                    throw 'Unable to start DEV synchronization.'
                }

                $started = $true

                $syncProcess.BeginOutputReadLine()
                $syncProcess.BeginErrorReadLine()

                $syncProcess.StandardInput.AutoFlush = $true

                while (-not $syncProcess.HasExited) {
                    if (-not $stopRequested -and $devStopEvent.WaitOne(0)) {
                        $stopRequested = $true
                        Write-Host 'Arret DEV confirme depuis un autre terminal.' -ForegroundColor Yellow
                        $syncProcess.StandardInput.WriteLine('STOP')
                    }
                    if ([Console]::KeyAvailable) {
                        $key = [Console]::ReadKey($true)

                        if (
                            $key.Key -eq [ConsoleKey]::C -and
                            ($key.Modifiers -band [ConsoleModifiers]::Control)
                        ) {
                            if (-not $stopRequested) {
                                $stopRequested = $true

                                Write-Host 'Graceful DEV shutdown requested.' -ForegroundColor Yellow

                                $syncProcess.StandardInput.WriteLine('STOP')
                            }
                        }
                    }

                    Start-Sleep -Milliseconds 100
                }

                $syncProcess.WaitForExit()

                if ($syncProcess.ExitCode -eq 42 -and -not $stopRequested) {
                    $reconciliationAttempts++
                    $lock = Wait-AydraOperationLock $lockPath
                    Assert-AydraNoDevWatcher $root
                    Assert-AydraNoInterruptedSync $root
                    if ($reconciliationAttempts -gt 2) { Stop-AydraProfile $profile; throw 'DEV reconciliation retry limit reached; DEV stopped.' }
                    [Console]::TreatControlCAsInput = $previousCtrlMode
                    Write-Host 'Reconciling DEV sources with a fresh A9 preflight and cached rebuild.' -ForegroundColor Yellow
                    Repair-AydraDevSources $profile $profiles $root $HistoricalDirectory
                    $lock.Dispose(); $lock = $null
                    continue
                }

                $syncFailed = ($syncProcess.ExitCode -ne 0)
                $unexpectedExit = (-not $stopRequested)

                if ($syncFailed -or $unexpectedExit) {
                    Write-Warning 'DEV synchronization ended unexpectedly. Graceful shutdown required.'
                }

                # Reacquire the official operation lock.
                $lock = Wait-AydraOperationLock $lockPath

                Assert-AydraNoDevWatcher $root

                $interrupted = Test-Path -LiteralPath (
                    Join-Path $root 'dev-sync-incomplete.json'
                )

                if ($interrupted) {
                    Write-Warning 'Interrupted synchronization marker retained. Recovery required.'
                }

                Write-Host 'Stopping DEV services gracefully.' -ForegroundColor Cyan

                Stop-AydraProfile $profile

                $remaining = (
                    Invoke-AydraDocker @(
                        'ps',
                        '-q',
                        '--filter',
                        'label=com.docker.compose.project=aydra-dev'
                    )
                ).Trim()

                if ($remaining) {
                    throw 'Some DEV containers are still running.'
                }

                Write-Host 'DEV stopped. Data retained.' -ForegroundColor Green

                if ($interrupted -or $syncFailed -or $unexpectedExit) {
                    throw 'DEV stopped after synchronization incident. Inspect status and recovery marker.'
                }

                break

            } finally {
                try {
                    if ($started -and -not $syncProcess.HasExited) {
                        $syncProcess.StandardInput.Close()
                        $syncProcess.WaitForExit()
                    }
                } finally {
                    $syncProcess.Dispose()
                    [Console]::TreatControlCAsInput = $previousCtrlMode
                }
            }
            }
        }
        return
    }
} catch {
    $originalFailure = $_.Exception.Message
    # V13: collect only allowlisted state fields; never raw logs or environment.
    try {
        if ($root -and (Test-Path -LiteralPath $root)) {
            $journal = Join-Path $root 'incident-v13.jsonl'
            if ((Test-Path -LiteralPath $journal) -and (Get-Item -LiteralPath $journal).Length -gt 1048576) {
                Move-Item -LiteralPath $journal -Destination ($journal+'.previous') -Force
            }
            foreach ($service in @('mysql','redis','horizon','provisioning','scheduler','php-fpm','nginx','vite')) {
                try {
                    $id = (Invoke-AydraDocker @('ps','-aq','--filter','label=com.docker.compose.project=aydra-dev','--filter',"label=com.docker.compose.service=$service") -Timeout 5).Trim()
                    if ($id -notmatch '^[0-9a-f]{12,64}$') { continue }
                    $state = (Invoke-AydraDocker @('inspect',$id,'--format','{{.State.Status}}|{{.State.ExitCode}}|{{.State.OOMKilled}}|{{.RestartCount}}|{{.Config.StopSignal}}|{{if .State.Health}}{{.State.Health.Status}}{{else}}none{{end}}') -Timeout 5).Trim()
                    if ($state -match '^(created|running|paused|restarting|removing|exited|dead)\|[0-9]+\|(true|false)\|[0-9]+\|(?:SIG[A-Z0-9]+|[0-9]*|<no value>)\|(healthy|unhealthy|starting|none)$') {
                        @{time=[DateTime]::UtcNow.ToString('o');service=$service;state=$state} | ConvertTo-Json -Compress | Add-Content -LiteralPath $journal -Encoding UTF8
                    }
                } catch { }
            }
        }
    } catch { }
    # Never dump exceptions containing a Compose model, secret or SQL payload.
    Write-Host ('AYDRA operation stopped: '+$originalFailure) -ForegroundColor Red
    exit 1
} finally {
    try {
        if ($stableSessionLock) {
            $stableSessionLock.Dispose()
        }
    } finally {
        try {
            if ($lock) { $lock.Dispose() }
        } finally {
            if ($devStopEvent) { $devStopEvent.Dispose() }
        }
    }
}
