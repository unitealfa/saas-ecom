#Requires -Version 5.1
# Consultation only. Never starts, builds, migrates or seeds a service.
function Get-AydraPlanContainer([string]$Service) {
    if ($Service -cnotin @('mysql','php-fpm')) { throw 'Invalid DEV plan service.' }
    $ids = @((Invoke-AydraDocker @('ps','-q','--no-trunc','--filter','label=com.docker.compose.project=aydra-dev','--filter',"label=com.docker.compose.service=$Service")) -split '\r?\n' | Where-Object { $_ })
    if ($ids.Count -ne 1 -or $ids[0] -cnotmatch '^[0-9a-f]{64}$') { throw "DEV $Service unavailable; no service started." }
    $c = @((Invoke-AydraDocker @('inspect','--type','container',$ids[0])) | ConvertFrom-Json -ErrorAction Stop)[0]
    if ($c.Id -cne $ids[0] -or $c.Name -cne "/aydra-dev-$Service-1" -or -not $c.State.Running -or $c.State.Health.Status -cne 'healthy' -or $c.Config.Labels.'com.docker.compose.project' -cne 'aydra-dev' -or $c.Config.Labels.'com.docker.compose.service' -cne $Service -or $c.HostConfig.Privileged) { throw 'DEV container identity or health invalid.' }
    return $c
}
function Get-AydraPlanServer($Container) {
    $command = 'export MYSQL_PWD="$(cat /run/secrets/mysql_root_password)"; exec mysql --protocol=socket -uroot --batch --skip-column-names'
    $sql = "SELECT @@server_uuid; SELECT SCHEMA_NAME FROM information_schema.SCHEMATA WHERE SCHEMA_NAME='aydra' OR LEFT(SCHEMA_NAME,9)='boutique_' ORDER BY SCHEMA_NAME;`n"
    $lines = @((Invoke-AydraDocker -Arguments @('exec','-i',$Container.Id,'sh','-ec',$command) -InputText $sql) -split '\r?\n' | Where-Object { $_ })
    if ($lines.Count -lt 2 -or $lines[0] -cnotmatch '^[0-9a-fA-F]{8}(?:-[0-9a-fA-F]{4}){3}-[0-9a-fA-F]{12}$') { throw 'Independent MySQL identity unavailable.' }
    $schemas = @($lines | Select-Object -Skip 1)
    if ('aydra' -cnotin $schemas -or @($schemas | Where-Object { $_ -cnotmatch '^(?:aydra|boutique_[a-zA-Z0-9_-]{1,55})$' }).Count) { throw 'Independent database inventory invalid.' }
    return [pscustomobject]@{Uuid=$lines[0].ToLowerInvariant();Schemas=$schemas}
}
function Invoke-AydraDevPlan([string]$Root,[string]$Repo,[string]$HistoricalDirectory,[switch]$Prepare,[switch]$ApproveDataChanges,[switch]$RecordDataSnapshot) {
    $current = Get-AydraDevBuildFingerprint
    $record = Join-Path $Root 'dev/build-fingerprint.txt'
    if (Test-Path -LiteralPath $record) {
        $saved = [IO.File]::ReadAllText((Get-AydraPrivateFile $record).Path).Trim()
        if ($saved -ceq $current) { Write-Host 'Local build inputs match recorded fingerprint (not proof of live image content).' }
        else { Write-Host 'Local build inputs differ: rebuild requires review.' -ForegroundColor Yellow }
    } else { Write-Host 'DEV build fingerprint unavailable.' -ForegroundColor Yellow }
    if (-not (Test-Path -LiteralPath $Root -PathType Container)) { throw 'DEV profile unavailable.' }
    $lockPath = Join-Path $Root 'operation.lock'
    if (Test-Path -LiteralPath $lockPath) { $null = Get-AydraPrivateFile $lockPath }
    $planLock = $null
    $temp = $null
    try {
        $planLock = [IO.File]::Open($lockPath,[IO.FileMode]::OpenOrCreate,[IO.FileAccess]::ReadWrite,[IO.FileShare]::None)
        Assert-AydraNoDevWatcher $Root
        if ($Prepare -and -not $ApproveDataChanges -and -not $RecordDataSnapshot -and (Test-Path -LiteralPath (Join-Path $Root 'a6-prepare-incomplete.json'))) {
            Assert-AydraNoMaintenanceIncident $Root
        } else { Assert-AydraNoInterruptedSync $Root }
        Assert-AydraEngine
        $inventory = Get-AydraInventory
        $profiles = @(foreach ($m in @('dev','stable')) { $p = Get-AydraProfile $m $Root $Repo; if ($p) { $p } })
        $dev = @($profiles | Where-Object Mode -ceq 'dev')
        if ($dev.Count -ne 1 -or -not $dev[0].Initialized) { throw 'DEV profile not initialized.' }
        foreach ($profile in $profiles) { Assert-AydraManagedEnv $profile }
        # Resolve the recorded historical directory under the plan lock.
        $historyFile = Join-Path $Root 'historical-directory.txt'
        if (-not $HistoricalDirectory -and (Test-Path -LiteralPath $historyFile)) {
            $HistoricalDirectory = [IO.File]::ReadAllText((Get-AydraPrivateFile $historyFile).Path).Trim()
            if ([string]::IsNullOrWhiteSpace($HistoricalDirectory)) {
                throw 'Recorded historical directory is empty.'
            }
        }
        if ($HistoricalDirectory) {
            if (-not [IO.Path]::IsPathRooted($HistoricalDirectory)) {
                throw 'Historical directory must be absolute.'
            }
            $HistoricalDirectory = [IO.Path]::GetFullPath($HistoricalDirectory)
            $null = Get-AydraPrivateFile (Join-Path $HistoricalDirectory 'application.env')
        }
        # Unlike Assert-AydraProfileSet, this does not regenerate interpolation files.
        Assert-AydraIsolation -Environments $profiles -Inventory $inventory -HistoricalDirectory $HistoricalDirectory
        # Recovery must precede source review and normal inventory.
        if (Test-Path -LiteralPath (Join-Path $Root 'a6-prepare-incomplete.json')) {
            if ($ApproveDataChanges -or $RecordDataSnapshot) { throw 'Recover interrupted consultation with plan dev -Prepare first.' }
            if (-not $Prepare) { throw 'Interrupted A6 consultation. Run plan dev -Prepare to recover.' }
            . (Join-Path $Repo 'deployment/docker/AydraDevPrepare.ps1')
            Invoke-AydraDevPrepare -Profile $dev[0] -Root $Root -Repo $Repo -Fingerprint $current
            return
        }
        # A6_SEEDER_SOURCE_REVIEW_V1
        # Source review only: never infer past execution or authorize maintenance.
        $seedPython = Get-Command python.exe -CommandType Application -ErrorAction Stop | Select-Object -First 1
        $seedScript = Join-Path $Repo 'deployment/docker/AydraSeederAudit.py'
        $seedOutput = @(& $seedPython.Source -B $seedScript --repo $Repo)
        if ($LASTEXITCODE -ne 0) { throw 'Seeder source review failed.' }
        $seedReport = ($seedOutput -join "`n") | ConvertFrom-Json -ErrorAction Stop
        if ($seedReport.version -ne 1 -or $seedReport.kind -cne 'source_review_only' -or $seedReport.execution_authorized -ne $false -or $seedReport.history_created -ne $false -or $seedReport.dependency_review_complete -ne $false) { throw 'Invalid seeder source report.' }
        Write-Host '=== Seeder source review (not execution history) ==='
        foreach ($status in $seedReport.counts.PSObject.Properties) {
            Write-Host ('  {0}: {1}' -f $status.Name,$status.Value)
        }
        foreach ($category in @($seedReport.seeders | Group-Object category)) {
            Write-Host ('  {0}: {1}' -f $category.Name,$category.Count)
        }
        foreach ($seed in @($seedReport.seeders)) {
            if ($seed.source_status -cne 'matches_audited_source') {
                Write-Host ('  REVIEW: {0}: {1}' -f $seed.source_status,$seed.path) -ForegroundColor Yellow
            }
            foreach ($dep in @($seed.known_dependencies)) {
                if ($dep.status -cnotin @('matches_audited_source','matches_normalized_transcript')) {
                    Write-Host ('  DEPENDENCY REVIEW: {0}: {1}' -f $dep.status,$dep.path) -ForegroundColor Yellow
                }
            }
        }
        Write-Host 'Seeder execution history unknown; no seeder authorized.' -ForegroundColor Yellow
        # A6_MIGRATION_SOURCE_BASELINE_V1
        $sourcePython = Get-Command python.exe -CommandType Application -ErrorAction Stop | Select-Object -First 1
        $sourceModule = Join-Path $Repo 'deployment/docker/AydraMigrationSourceBaseline.py'
        $sourceResult = @(& $sourcePython.Source -B $sourceModule --check --repo $Repo)
        if ($LASTEXITCODE -notin @(0,1)) { throw 'Migration source baseline check failed.' }
        $sourceReport = ($sourceResult -join "`n") | ConvertFrom-Json -ErrorAction Stop
        if ($sourceReport.kind -cne 'migration_source_comparison' -or $sourceReport.execution_authorized -ne $false -or $sourceReport.application_proof -ne $false) { throw 'Invalid migration source baseline report.' }
        Write-Host '=== Migration source baseline (not application history) ==='
        foreach ($scope in @('central','tenant')) {
            $entry = $sourceReport.scopes.$scope
            Write-Host ('  {0}: {1} unchanged, {2} new, {3} modified, {4} removed' -f $scope,$entry.unchanged,@($entry.new).Count,@($entry.modified).Count,@($entry.removed).Count)
            foreach ($kind in @('new','modified','removed')) {
                foreach ($name in @($entry.$kind)) { Write-Host ('  SOURCE REVIEW: {0}: {1}: {2}' -f $scope,$kind,$name) -ForegroundColor Yellow }
            }
        }
        Write-Host 'Source baseline provides no proof of historical application; maintenance remains disabled.' -ForegroundColor Yellow
        # A6_PREPARE_SQL_V1
        if ($Prepare) {
            . (Join-Path $Repo 'deployment/docker/AydraDevPrepare.ps1')
            Invoke-AydraDevPrepare -Profile $dev[0] -Root $Root -Repo $Repo -Fingerprint $current -ApproveDataChanges:$ApproveDataChanges -RecordDataSnapshot:$RecordDataSnapshot
            return
        }
        $mysql = Get-AydraPlanContainer 'mysql'
        $php = Get-AydraPlanContainer 'php-fpm'
        $mounts = @($mysql.Mounts | Where-Object Destination -ceq '/var/lib/mysql')
        if ($mounts.Count -ne 1 -or $mounts[0].Type -cne 'volume' -or $mounts[0].Name -cne $dev[0].VolumeNames.Mysql -or $mounts[0].Name -cne 'aydra-dev-mysql-data') { throw 'DEV MySQL volume identity invalid.' }
        $network = 'aydra-dev_backend'
        if (@($mysql.NetworkSettings.Networks.PSObject.Properties.Name).Count -ne 1 -or $null -eq $mysql.NetworkSettings.Networks.PSObject.Properties[$network] -or $null -eq $php.NetworkSettings.Networks.PSObject.Properties[$network]) { throw 'DEV backend network identity invalid.' }
        if ($mysql.NetworkSettings.Networks.$network.NetworkID -cne $php.NetworkSettings.Networks.$network.NetworkID) { throw 'DEV network mismatch.' }
        foreach ($value in @('AYDRA_ISOLATION_MODE=dev','DB_CONNECTION=mysql','DB_HOST=mysql','DB_PORT=3306','DB_DATABASE=aydra','DB_USERNAME=aydra_dev_app','DB_URL=','DB_SOCKET=')) {
            if ($value -cnotin $php.Config.Env) { throw 'DEV PHP environment identity invalid.' }
        }
        $expectedImage = (Invoke-AydraDocker @('image','inspect',$dev[0].Images.web,'--format','{{.Id}}')).Trim()
        if ($php.Image -cne $expectedImage) { throw 'Active DEV web image differs from the local tagged image.' }
        # A stale image must not execute the new command until a reviewed maintenance build.
        foreach ($rel in @('app/Console/Commands/Central/DevMigrationInventoryCommand.php','app/Services/Central/Deployments/DevMigrationInventory.php')) {
            $local = (Get-FileHash -LiteralPath (Join-Path $Repo $rel) -Algorithm SHA256).Hash.ToLowerInvariant()
            try { $remote = (Invoke-AydraDocker @('exec','--user','82:82',$php.Id,'sha256sum',"/app/$rel")).Trim() }
            catch { throw 'DEV inventory code absent from active image. A reviewed maintenance build is required; no rebuild performed.' }
            if ($remote -cnotmatch ('^'+$local+'\s+')) { throw 'DEV inventory code differs from local sources; no rebuild performed.' }
        }
        $server = Get-AydraPlanServer $mysql
        $json = Invoke-AydraDocker -Arguments @('exec','--user','82:82','--workdir','/app',$php.Id,'/usr/local/bin/aydra-with-secrets','php','artisan','aydra:dev-migration-inventory','--no-interaction','--no-ansi') -Timeout 180
        $data = $json | ConvertFrom-Json -ErrorAction Stop
        if ($data.server_uuid -ine $server.Uuid -or $data.central.database -cne 'aydra') { throw 'Inventory server or central database mismatch.' }
        $reported = @('aydra') + @($data.tenants | Where-Object exists | ForEach-Object database) + @($data.orphans)
        if (@(Compare-Object -ReferenceObject @($server.Schemas | Sort-Object -Unique) -DifferenceObject @($reported | Sort-Object -Unique) -CaseSensitive).Count) { throw 'Application cannot see all DEV tenant databases.' }
        $mysqlAfter = Get-AydraPlanContainer 'mysql'
        $phpAfter = Get-AydraPlanContainer 'php-fpm'
        if ($mysqlAfter.Id -cne $mysql.Id -or $phpAfter.Id -cne $php.Id -or $phpAfter.Image -cne $php.Image) { throw 'DEV container changed during inventory.' }
        $serverAfter = Get-AydraPlanServer $mysqlAfter
        if ($serverAfter.Uuid -cne $server.Uuid -or @(Compare-Object -ReferenceObject $server.Schemas -DifferenceObject $serverAfter.Schemas -CaseSensitive).Count) { throw 'DEV server inventory changed during observation.' }
        if ((Get-AydraDevBuildFingerprint) -cne $current) { throw 'Local build inputs changed during plan.' }
        $temp = Join-Path ([IO.Path]::GetTempPath()) ('aydra-plan-'+[guid]::NewGuid().ToString('N'))
        Set-AydraPrivateDirectory $temp
        $file = Join-Path $temp 'inventory.json'
        [IO.File]::WriteAllText($file,$json,[Text.UTF8Encoding]::new($false))
        $python = Get-Command python.exe -CommandType Application -ErrorAction Stop | Select-Object -First 1
        $arguments = @('-B',(Join-Path $Repo 'deployment/docker/AydraMigrationHistory.py'),'--repo',$Repo,'--inventory',$file,'--expected-server-uuid',$server.Uuid)
        $history = Join-Path $Root 'dev/migration-history.json'
        if (Test-Path -LiteralPath $history) { $arguments += @('--history',(Get-AydraPrivateFile $history).Path) }
        $result = @(& $python.Source @arguments)
        $code = $LASTEXITCODE
        if ($code -notin @(0,1)) { throw 'Migration history comparison failed.' }
        $report = ($result -join "`n") | ConvertFrom-Json -ErrorAction Stop
        foreach ($db in $report.databases) {
            Write-Host "Database: $($db.database)"
            if ($db.archived -eq $true) {
                Write-Host '  Boutique archivee : base conservee ; migrations en attente apres restauration uniquement.' -ForegroundColor Yellow
            }
            if ($db.migrations) {
                $db.migrations.PSObject.Properties | Group-Object Value | ForEach-Object { Write-Host ('  {0}: {1}' -f $_.Name,$_.Count) }
                foreach ($migration in $db.migrations.PSObject.Properties) { if ($migration.Value -cne 'verified_against_registry') { Write-Host ('  {0}: {1}' -f $migration.Value,$migration.Name) } }
            }
        }
        foreach ($blocker in $report.blockers) { Write-Host "BLOCKED: $blocker" -ForegroundColor Yellow }
        Write-Host 'Seeder history and historical enrollment not implemented; no operations authorized.' -ForegroundColor Yellow
        if (@($report.blockers).Count -gt 0) {
            Write-Host 'Inventory completed with blockers; maintenance execution remains disabled.' -ForegroundColor Yellow
        } else {
            Write-Host 'Inventory completed; maintenance execution remains disabled.' -ForegroundColor Green
        }
    } finally {
        try {
            if ($temp -and (Test-Path -LiteralPath $temp)) {
                $file = Join-Path $temp 'inventory.json'
                if (Test-Path -LiteralPath $file) { Remove-Item -LiteralPath $file -Force }
                Remove-Item -LiteralPath $temp -Force
            }
        } finally { if ($planLock) { $planLock.Dispose() } }
    }
}
