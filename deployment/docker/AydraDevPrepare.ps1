#Requires -Version 5.1
# SQL-only consultation: never runs Laravel, migrations, seeders or workers.
function Invoke-AydraDevPrepare($Profile,[string]$Root,[string]$Repo,[string]$Fingerprint,[switch]$ApproveDataChanges,[switch]$RecordDataSnapshot,[switch]$MaintenancePlan,[switch]$StartupInspection,[switch]$CheckFreePlan,[switch]$AutomaticConsultation) {
    if ($AutomaticConsultation -and (-not $MaintenancePlan -or $ApproveDataChanges -or $RecordDataSnapshot)) { throw 'Invalid automatic SQL inspection arguments.' }
    if ($CheckFreePlan -and -not $MaintenancePlan) { throw 'Free plan inspection requires a maintenance plan.' }
    if ($StartupInspection -and (-not $MaintenancePlan -or $ApproveDataChanges -or $RecordDataSnapshot)) { throw 'Invalid A9 SQL inspection arguments.' }
    if ($Profile.Mode -cne 'dev' -or -not $Profile.Initialized) { throw 'DEV profile required.' }
    $name = 'aydra-dev-mysql-1'
    $volume = 'aydra-dev-mysql-data'
    $network = 'aydra-dev_backend'
    if ($Profile.VolumeNames.Mysql -cne $volume) { throw 'Unexpected DEV volume.' }
    $running = (Invoke-AydraDocker @('ps','-q','--filter','label=com.docker.compose.project=aydra-dev')).Trim()
    $markerPath = Join-Path $Root 'a6-prepare-incomplete.json'
    $recover = Test-Path -LiteralPath $markerPath
    if ($running -and -not $recover) { throw 'DEV must be stopped before consultation.' }
    $before = @((Invoke-AydraDocker @('inspect','--type','container',$name)) | ConvertFrom-Json)[0]
    $id = $before.Id
    if ($id -cnotmatch '^[0-9a-f]{64}$') { throw 'Invalid MySQL identity.' }
    function Assert-PrepareMysql($c) {
        if ($c.Id -cne $id -or $c.Name -cne "/$name" -or $c.Config.Labels.'com.docker.compose.project' -cne 'aydra-dev' -or $c.Config.Labels.'com.docker.compose.service' -cne 'mysql' -or $c.HostConfig.Privileged -or $c.Image -cne $before.Image) { throw 'DEV MySQL identity mismatch.' }
        $m = @($c.Mounts | Where-Object Type -ceq 'volume')
        if ($m.Count -ne 1 -or $m[0].Name -cne $volume -or $m[0].Destination -cne '/var/lib/mysql') { throw 'DEV MySQL mount mismatch.' }
        $nets = @($c.NetworkSettings.Networks.PSObject.Properties.Name)
        if ($nets.Count -ne 1 -or $nets[0] -cne $network -or ($c.HostConfig.PortBindings -and @($c.HostConfig.PortBindings.PSObject.Properties).Count -gt 0)) { throw 'DEV MySQL network mismatch.' }
    }
    Assert-PrepareMysql $before
    $crashRecovery = (-not $recover -and $StartupInspection -and $before.State.Status -ceq 'exited' -and $before.State.ExitCode -eq 137 -and -not $before.State.OOMKilled)
    if (-not $recover -and -not $crashRecovery -and ($before.State.Status -cne 'exited' -or $before.State.ExitCode -ne 0 -or $before.State.OOMKilled)) { throw 'Clean MySQL shutdown not confirmed. Only a verified non-OOM exit 137 is automatically recoverable.' }
    $consumers = @((Invoke-AydraDocker @('ps','-aq','--no-trunc','--filter',"volume=$volume")) -split '\r?\n' | Where-Object { $_ })
    if ($consumers.Count -ne 1 -or $consumers[0] -cne $id) { throw 'Unexpected DEV volume consumer.' }
    $v = @((Invoke-AydraDocker @('volume','inspect',$volume)) | ConvertFrom-Json)[0]
    if ($v.Name -cne $volume -or $v.Driver -cne 'local' -or $v.Options -or $v.Labels.'com.docker.compose.project' -cne 'aydra-dev') { throw 'DEV volume ownership mismatch.' }
    $n = @((Invoke-AydraDocker @('network','inspect',$network)) | ConvertFrom-Json)[0]
    if (-not $n.Internal -or $n.Labels.'com.docker.compose.project' -cne 'aydra-dev' -or $n.Id -cne $before.NetworkSettings.Networks.$network.NetworkID) { throw 'DEV network ownership mismatch.' }
    function Assert-PrepareStopped {
        $c = @((Invoke-AydraDocker @('inspect','--type','container',$id)) | ConvertFrom-Json)[0]
        Assert-PrepareMysql $c
        if ($c.State.Status -cne 'exited' -or $c.State.ExitCode -ne 0 -or $c.State.OOMKilled) { throw 'MySQL clean shutdown not confirmed; recovery marker retained.' }
        if ((Invoke-AydraDocker @('ps','-q','--filter','label=com.docker.compose.project=aydra-dev')).Trim()) { throw 'DEV still running; recovery marker retained.' }
    }
    function Remove-PrepareMarker([string]$Expected) {
        $actual = [IO.File]::ReadAllText((Get-AydraPrivateFile $markerPath).Path)
        if ($actual -cne $Expected) { throw 'Prepare marker changed; manual review required.' }
        Remove-Item -LiteralPath $markerPath -ErrorAction Stop
    }
    if ($recover) {
        if ($MaintenancePlan) { throw 'Recover interrupted consultation with plan dev -Prepare first.' }
        $markerText = [IO.File]::ReadAllText((Get-AydraPrivateFile $markerPath).Path)
        $m = $markerText | ConvertFrom-Json -ErrorAction Stop
        if ($m.version -ne 1 -or $m.mode -cne 'dev' -or $m.kind -cne 'sql_prepare' -or $m.container_id -cne $id -or $m.image -cne $before.Image -or $m.volume -cne $volume -or $m.network_id -cne $n.Id -or $m.token -cnotmatch '^[0-9a-f]{32}$') { throw 'Prepare recovery marker identity mismatch; no automatic recovery.' }
        $active = @((Invoke-AydraDocker @('ps','-q','--no-trunc','--filter','label=com.docker.compose.project=aydra-dev')) -split '\r?\n' | Where-Object { $_ })
        if (@($active | Where-Object { $_ -cne $id }).Count) { throw 'Other DEV services running; no automatic recovery.' }
        if ((Read-Host 'Interrupted SQL consultation found. Stop only recorded DEV MySQL and clear marker? Type RECOVER-PREPARE') -cne 'RECOVER-PREPARE') { Write-Host 'Recovery cancelled; marker retained.'; return }
        $c = @((Invoke-AydraDocker @('inspect','--type','container',$id)) | ConvertFrom-Json)[0]
        Assert-PrepareMysql $c
        if ($c.State.Running) { Invoke-AydraDocker -Arguments @('stop','--timeout','-1',$id) -Timeout 0 -Interactive }
        Assert-PrepareStopped
        Remove-PrepareMarker $markerText
        Write-Host '[PASS] A6_PREPARE_RECOVERED' -ForegroundColor Green
        return
    }
    if ($crashRecovery) {
        # No app or worker is running. Preserve the crash-state bytes before InnoDB recovery.
        $effective = Get-AydraComposeConfiguration $Profile
        $mysqlRef = $effective.services.mysql.image
        if ($before.Config.Image -cne $mysqlRef -or $before.Image -cne (Invoke-AydraDocker @('image','inspect',$mysqlRef,'--format','{{.Id}}')).Trim()) { throw 'MySQL crash recovery image mismatch.' }
        $backup = Join-Path $Profile.Directory ('mysql-incident-'+[guid]::NewGuid().ToString('N'))
        Set-AydraPrivateDirectory $backup
        if ($backup.Contains(',')) { throw 'Unsupported incident backup path.' }
        $helper = (Invoke-AydraDocker @('image','inspect',$Profile.Images.worker,'--format','{{.Id}}')).Trim()
        if ($helper -cnotmatch '^sha256:[0-9a-f]{64}$') { throw 'Incident backup helper identity invalid.' }
        if ((Invoke-AydraDocker @('ps','-q','--filter',"volume=$volume")).Trim()) { throw 'Incident volume in use.' }
        $null = Invoke-AydraDocker -Arguments @('run','--rm','--network','none','--security-opt','no-new-privileges:true','--user','0:0','--entrypoint','tar','--mount',"type=volume,src=$volume,dst=/data,readonly",'--mount',"type=bind,src=$backup,dst=/backup",$helper,'-C','/data','-cf','/backup/mysql-crash.tar','.') -Timeout 1800
        $null = Invoke-AydraDocker -Arguments @('run','--rm','--network','none','--security-opt','no-new-privileges:true','--user','0:0','--entrypoint','tar','--mount',"type=bind,src=$backup,dst=/backup,readonly",$helper,'-tf','/backup/mysql-crash.tar') -Timeout 1800
        $archive = Join-Path $backup 'mysql-crash.tar'
        if ((Get-Item -LiteralPath $archive).Length -le 0) { throw 'Empty incident archive.' }
        Write-AydraText (Join-Path $backup 'incident.json') (@{kind='mysql_unclean_physical_copy';mode='dev';container_id=$id;image=$before.Image;volume=$volume;sha256=(Get-FileHash -LiteralPath $archive -Algorithm SHA256).Hash;verified_restore=$false} | ConvertTo-Json -Compress) -New
        Write-Host "MySQL exit 137: crash-state archive retained at $backup (not a validated backup)." -ForegroundColor Yellow
    }
    if ($RecordDataSnapshot) { Assert-AydraDevDataReview $Root }
    $snapshotRows = @()
    $reviewFingerprint = if ($ApproveDataChanges -or $RecordDataSnapshot -or $MaintenancePlan) { Get-AydraDevDataFingerprint } else { $null }
    $centralPending = $null
    $manifest = @{}
    foreach ($scope in @('central','tenant')) {
        $manifest[$scope] = @(Get-ChildItem -LiteralPath (Join-Path $Repo "database/migrations/$scope") -File -Filter '*.php' | ForEach-Object {
            if ($_.Attributes -band [IO.FileAttributes]::ReparsePoint -or $_.BaseName -cnotmatch '^[A-Za-z0-9_]{1,255}$') { throw 'Unexpected migration file.' }
            $_.BaseName
        } | Sort-Object)
        if (-not $manifest[$scope].Count) { throw 'Empty migration manifest.' }
    }
    if ($StartupInspection -or $AutomaticConsultation) { Write-Host 'AYDRA: automatic read-only SQL preflight (DEV MySQL only).' }
    elseif ((Read-Host 'Start only DEV MySQL for read-only SQL consultation? Type PLAN') -cne 'PLAN') { Write-Host 'Consultation cancelled.'; return }
    $requested = $false
    $complete = $false
    $blockers = [System.Collections.Generic.List[string]]::new()
    $command = 'export MYSQL_PWD="$(cat /run/secrets/mysql_root_password)"; exec mysql --protocol=socket -uroot --batch --raw --skip-column-names --skip-reconnect'
    function Read-PrepareSql([string]$query) {
        $sql = "START TRANSACTION READ ONLY;`n$query`nROLLBACK;`n"
        @((Invoke-AydraDocker -Arguments @('exec','-i',$id,'sh','-ec',$command) -InputText $sql -Timeout 120) -split '\r?\n' | Where-Object { $_ -ne '' })
    }
    function Test-PrepareTable([string]$db,[string]$table) {
        if ($db -cnotmatch '^[A-Za-z0-9_-]{1,64}$' -or $table -cnotmatch '^[a-z_]+$') { throw 'Invalid SQL identifier.' }
        $r = @(Read-PrepareSql "SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA='$db' AND TABLE_NAME='$table' AND TABLE_TYPE='BASE TABLE';")
        if ($r.Count -ne 1 -or $r[0] -notin @('0','1')) { throw 'Invalid table count.' }
        return $r[0] -ceq '1'
    }
    try {
        # Record the exact resource before requesting Docker start.
        $markerText = @{version=1;mode='dev';kind='sql_prepare';container_id=$id;image=$before.Image;volume=$volume;network_id=$n.Id;token=[guid]::NewGuid().ToString('N');created_at=[DateTime]::UtcNow.ToString('o')} | ConvertTo-Json -Compress
        Write-AydraText $markerPath $markerText -New
        $markerText = [IO.File]::ReadAllText((Get-AydraPrivateFile $markerPath).Path)
        $requested = $true
        $null = Invoke-AydraDocker @('start',$id)
        $ready = $false
        for ($i=0; $i -lt 90; $i++) {
            $c = @((Invoke-AydraDocker @('inspect','--type','container',$id)) | ConvertFrom-Json)[0]
            Assert-PrepareMysql $c
            if (-not $c.State.Running) { throw 'MySQL stopped unexpectedly.' }
            if ($c.State.Health.Status -ceq 'healthy') { $ready=$true; break }
            Start-Sleep -Seconds 2
        }
        if (-not $ready) { throw 'DEV MySQL not healthy.' }
        $server = Get-AydraPlanServer (Get-AydraPlanContainer 'mysql')
        $freePlanReady = $null
        if ($CheckFreePlan) {
            foreach ($table in @('plans','plan_features','features')) {
                if (-not (Test-PrepareTable 'aydra' $table)) { throw 'Free plan tables are missing; resolve central migrations first.' }
            }
            $query = @'
SELECT CASE WHEN (SELECT COUNT(*) FROM aydra.plans WHERE is_default=1)=1 AND EXISTS (
 SELECT 1 FROM aydra.plans p WHERE p.is_default=1
 AND p.is_active=1 AND p.deleted_at IS NULL
 AND EXISTS (SELECT 1 FROM aydra.features f JOIN aydra.plan_features pf ON pf.feature_id=f.id AND pf.plan_id=p.id
     WHERE f.code='shops' AND f.is_active=1 AND f.deleted_at IS NULL AND f.value_type=2 AND f.quota_scope=1 AND f.period=1 AND pf.is_active=1)
 AND ((p.code<>'free' OR p.name<>'Gratuit complet') OR (
 p.monthly_price=0 AND p.annual_price=0
 AND NOT EXISTS (SELECT 1 FROM aydra.features f WHERE f.is_active=1 AND f.deleted_at IS NULL AND f.code NOT IN ('landing_pages','landing_page_urls_per_page','landing_pages_per_product') AND NOT EXISTS
     (SELECT 1 FROM aydra.plan_features pf WHERE pf.plan_id=p.id AND pf.feature_id=f.id AND pf.is_active=1 AND ((f.code='shops' AND pf.`limit`=2) OR (f.code<>'shops' AND pf.`limit` IS NULL))))
 AND NOT EXISTS (SELECT 1 FROM aydra.plan_features pf LEFT JOIN aydra.features f ON f.id=pf.feature_id
     WHERE pf.plan_id=p.id AND (f.id IS NULL OR f.is_active<>1 OR f.deleted_at IS NOT NULL OR (f.code NOT IN ('landing_pages','landing_page_urls_per_page','landing_pages_per_product') AND (pf.is_active<>1 OR ((f.code='shops' AND (pf.`limit` IS NULL OR pf.`limit`<>2)) OR (f.code<>'shops' AND pf.`limit` IS NOT NULL))))))
))
) THEN 1 ELSE 0 END;
'@
            $observedFree = @(Read-PrepareSql $query)
            if ($observedFree.Count -ne 1 -or $observedFree[0] -cnotin @('0','1')) { throw 'Invalid free plan observation.' }
            $freePlanReady = $observedFree[0] -ceq '1'
        }
        Write-Host '=== LIVE DEV SQL INVENTORY (no Laravel or image proof) ==='
        Write-Host "MySQL UUID: $($server.Uuid)"
        $tenants = @((Read-PrepareSql "SELECT JSON_OBJECT('id',id,'uuid',uuid,'slug',slug,'schema_version',schema_version,'archived',IF(deleted_at IS NULL,0,1)) FROM aydra.tenants ORDER BY id;") | ForEach-Object { $_ | ConvertFrom-Json -ErrorAction Stop })
        $known = @('aydra')
        foreach ($tenant in $tenants) {
            if ([string]$tenant.id -cnotmatch '^[1-9][0-9]*$' -or $tenant.uuid -cnotmatch '^[0-9a-fA-F]{8}(?:-[0-9a-fA-F]{4}){3}-[0-9a-fA-F]{12}$' -or $tenant.slug -cnotmatch '^[a-zA-Z0-9_-]{1,55}$') { throw 'Invalid tenant identity.' }
            $db = 'boutique_'+$tenant.slug
            if ($db -in $known) { throw 'Duplicate tenant database.' }
            $known += $db
            if ($db -cnotin $server.Schemas) { $blockers.Add("${db}:missing_database"); continue }
            if (-not (Test-PrepareTable $db 'shop')) { $blockers.Add("${db}:missing_shop") }
            else {
                $q = 'SELECT tenant_uuid FROM `{0}`.`shop` WHERE singleton=1;' -f $db
                $shop = @(Read-PrepareSql $q)
                if ($shop.Count -ne 1 -or $shop[0] -cne $tenant.uuid) { $blockers.Add("${db}:tenant_uuid_mismatch") }
            }
            $open = @(Read-PrepareSql "SELECT COUNT(*) FROM aydra.tenant_schema_deployments WHERE tenant_id=$($tenant.id) AND status IN (1,2);")
            if ($open.Count -ne 1 -or $open[0] -notmatch '^\d+$') { throw 'Invalid deployment count.' }
            if ([long]$open[0] -gt 0) { $blockers.Add("${db}:open_deployment") }
            if ($tenant.archived -eq 1) { Write-Host "ARCHIVED: $db" }
        }
        foreach ($db in $server.Schemas) {
            if ($db -cnotin $known) { $blockers.Add("${db}:orphan_database") }
            $scope = if ($db -ceq 'aydra') {'central'} else {'tenant'}
            if (-not (Test-PrepareTable $db 'migrations')) { $blockers.Add("${db}:missing_migrations_table"); continue }
            $applied = @(Read-PrepareSql ('SELECT migration FROM `{0}`.`migrations` ORDER BY migration;' -f $db))
            if (@($applied | Where-Object { $_ -cnotmatch '^[A-Za-z0-9_]{1,255}$' }).Count -or @($applied | Sort-Object -Unique).Count -ne $applied.Count) { throw 'Invalid migration history rows.' }
            $pending = @($manifest[$scope] | Where-Object { $_ -cnotin $applied })
            $unknown = @($applied | Where-Object { $_ -cnotin $manifest[$scope] })
            if ($scope -ceq 'central') { $centralPending = $pending.Count }
            if ($ApproveDataChanges -or $RecordDataSnapshot -or $MaintenancePlan) {
                $tenantUuid = $null; $version = $null
                if ($scope -ceq 'tenant' -and $db -cin $known) {
                    $observedTenant = @($tenants | Where-Object { ('boutique_'+$_.slug) -ceq $db })[0]
                    $tenantUuid = $observedTenant.uuid; $version = $observedTenant.schema_version
                }
                $snapshotRows += @{database=$db;tenant_uuid=$tenantUuid;schema_version=$version;applied=@($applied)}
            }
            Write-Host ("Database: {0} | applied={1} | pending={2} | unknown={3}" -f $db,$applied.Count,$pending.Count,$unknown.Count)
            foreach ($m in $pending) { Write-Host "  PENDING: $m" -ForegroundColor Yellow }
            foreach ($m in $unknown) { $blockers.Add("${db}:unknown_migration:$m") }
            if ($scope -eq 'tenant' -and $db -cin $known) {
                $t = @($tenants | Where-Object { ('boutique_'+$_.slug) -ceq $db })[0]
                $last = if ($applied.Count) { $applied[-1] } else { $null }
                if ($last -cne $t.schema_version) { $blockers.Add("${db}:schema_version_mismatch") }
                if ($t.schema_version -cnotin $manifest[$scope]) { $blockers.Add("${db}:schema_version_unknown") }
                elseif (@($pending | Where-Object { [string]::CompareOrdinal($_,$t.schema_version) -le 0 }).Count) { $blockers.Add("${db}:migration_gap") }
            }
        }
        $after = Get-AydraPlanServer (Get-AydraPlanContainer 'mysql')
        if ($after.Uuid -cne $server.Uuid -or @(Compare-Object -ReferenceObject $server.Schemas -DifferenceObject $after.Schemas -CaseSensitive).Count -or (Get-AydraDevBuildFingerprint) -cne $Fingerprint) { throw 'Server or sources changed during consultation.' }
        foreach ($b in $blockers) { Write-Host "BLOCKED: $b" -ForegroundColor Yellow }
        Write-Host 'Historical application hashes not verified by SQL mode; no maintenance authorized.' -ForegroundColor Yellow
        $complete = $true
    } finally {
        if ($requested) {
            $c = @((Invoke-AydraDocker @('inspect','--type','container',$id)) | ConvertFrom-Json)[0]
            Assert-PrepareMysql $c
            if ($c.State.Running) { Invoke-AydraDocker -Arguments @('stop','--timeout','-1',$id) -Timeout 0 -Interactive }
            $c = @((Invoke-AydraDocker @('inspect','--type','container',$id)) | ConvertFrom-Json)[0]
            Assert-PrepareMysql $c
            if ($c.State.Status -cne 'exited' -or $c.State.ExitCode -ne 0 -or $c.State.OOMKilled) { throw 'MySQL clean shutdown not confirmed.' }
        }
        if ($requested) {
            Assert-PrepareStopped
            if (-not $crashRecovery -or ($complete -and $blockers.Count -eq 0)) {
                Remove-PrepareMarker $markerText
            } else {
                Write-Warning 'Crash recovery SQL incomplete; consultation marker retained.'
            }
        }
        if ((Invoke-AydraDocker @('ps','-q','--filter','label=com.docker.compose.project=aydra-dev')).Trim()) { throw 'DEV still running; inspect before continuing.' }
    }
    if ($complete) {
        Write-Host '[PASS] A6_PREPARE_SQL_COMPLETED' -ForegroundColor Green
        Write-Host '[PASS] A6_PREPARE_DEV_STOPPED' -ForegroundColor Green
        Write-Host 'Consultation only. Laravel inventory and execution history remain separate.'
        # A6_SNAPSHOT_CONTINUITY_V1
        if ($ApproveDataChanges -or $RecordDataSnapshot -or $MaintenancePlan) {
            if ($blockers.Count -ne 0) { throw 'Snapshot continuity refused: structural blockers.' }
            $observation = @{version=1;mode='dev';server_uuid=$server.Uuid;data_fingerprint=$reviewFingerprint;databases=@($snapshotRows)} | ConvertTo-Json -Depth 8 -Compress
            $python = Get-Command python.exe -CommandType Application -ErrorAction Stop | Select-Object -First 1
            $argsCompare = @('-B',(Join-Path $Repo 'deployment/docker/AydraDataSnapshot.py'),'--repo',$Repo,'--compare')
            $records = @(Get-ChildItem -LiteralPath (Join-Path $Root 'dev') -File -Filter 'data-snapshot-*.json' -Force | Sort-Object Name)
            foreach ($file in $records) {
                if ($file.Name -cnotmatch '^data-snapshot-[0-9]{8}-[0-9]{6}-[0-9a-f]{32}\.json$') { throw 'Unexpected snapshot filename.' }
                $argsCompare += @('--snapshot',(Get-AydraPrivateFile $file.FullName).Path)
            }
            $output = @($observation | & $python.Source @argsCompare)
            if ($LASTEXITCODE -ne 0 -or $output.Count -ne 1) { throw 'Snapshot continuity comparison failed.' }
            $comparison = $output[0] | ConvertFrom-Json -ErrorAction Stop
            if ($comparison.kind -cne 'dev_snapshot_comparison' -or $comparison.application_proof -ne $false -or $comparison.execution_authorized -ne $false -or $comparison.data_fingerprint -cne $reviewFingerprint -or $comparison.server_uuid -ine $server.Uuid -or $comparison.snapshot_count -ne $records.Count) { throw 'Invalid snapshot comparison.' }
            if ($MaintenancePlan -and -not $records.Count) { throw 'Record a reviewed data snapshot before maintenance.' }
            if (-not $records.Count) { Write-Host 'No prior snapshot: bootstrap only; no execution evidence.' -ForegroundColor Yellow }
            else {
                Write-Host ('Snapshot continuity: '+$records.Count+' reference(s)')
                foreach ($kind in @('new','modified','removed')) {
                    foreach ($path in @($comparison.$kind)) { Write-Host ('  SOURCE '+$kind+': '+$path) }
                }
                foreach ($reason in @($comparison.blockers)) { Write-Host ('  BLOCKED: '+$reason) -ForegroundColor Yellow }
                if (@($comparison.blockers).Count -ne 0) { throw 'Previously observed migrations or database identity changed. Review refused.' }
                Write-Host '[PASS] A6_SNAPSHOT_CONTINUITY_CHECKED' -ForegroundColor Green
            }
        }
        if ($MaintenancePlan) {
            if ($blockers.Count -ne 0) { throw 'Maintenance plan refused: structural blockers.' }
            if ((Get-AydraDevBuildFingerprint) -cne $Fingerprint -or (Get-AydraDevDataFingerprint) -cne $reviewFingerprint) { throw 'Sources changed during maintenance observation.' }
            $output = @($observation | & $python.Source -B (Join-Path $Repo 'deployment/docker/AydraDataSnapshot.py') --repo $Repo)
            if ($LASTEXITCODE -ne 0 -or $output.Count -ne 1) { throw 'Maintenance observation failed.' }
            $report = $output[0] | ConvertFrom-Json -ErrorAction Stop
            if ($report.kind -cne 'dev_data_state_snapshot' -or $report.application_proof -ne $false -or $report.execution_authorized -ne $false -or $report.data_fingerprint -cne $reviewFingerprint -or $report.server_uuid -cne $server.Uuid) { throw 'Invalid maintenance observation.' }
            if ((Get-AydraDevDataFingerprint) -cne $reviewFingerprint) { throw 'Data sources changed during plan.' }
            if ($CheckFreePlan) { $report | Add-Member -NotePropertyName free_plan_ready -NotePropertyValue $freePlanReady }
            return $report
        }
        if ($RecordDataSnapshot) {
            if ($blockers.Count -ne 0) { throw 'Snapshot refused: structural blockers.' }
            Assert-AydraDevDataReview $Root
            if ((Get-AydraDevBuildFingerprint) -cne $Fingerprint -or (Get-AydraDevDataFingerprint) -cne $reviewFingerprint) { throw 'Sources changed during observation.' }
            if ((Read-Host 'Record observed SQL rows and CURRENT source hashes, not execution proof? Type RECORD-SNAPSHOT') -cne 'RECORD-SNAPSHOT') { Write-Host 'Snapshot cancelled.'; return }
            $observation = @{version=1;mode='dev';server_uuid=$server.Uuid;data_fingerprint=$reviewFingerprint;databases=@($snapshotRows)} | ConvertTo-Json -Depth 8 -Compress
            $python = Get-Command python.exe -CommandType Application -ErrorAction Stop | Select-Object -First 1
            $output = @($observation | & $python.Source -B (Join-Path $Repo 'deployment/docker/AydraDataSnapshot.py') --repo $Repo)
            if ($LASTEXITCODE -ne 0 -or $output.Count -ne 1) { throw 'Snapshot validation failed.' }
            $snapshot = $output[0] | ConvertFrom-Json -ErrorAction Stop
            if ($snapshot.kind -cne 'dev_data_state_snapshot' -or $snapshot.application_proof -ne $false -or $snapshot.execution_authorized -ne $false -or $snapshot.data_fingerprint -cne $reviewFingerprint -or $snapshot.server_uuid -ine $server.Uuid) { throw 'Invalid snapshot report.' }
            if ((Get-AydraDevBuildFingerprint) -cne $Fingerprint -or (Get-AydraDevDataFingerprint) -cne $reviewFingerprint) { throw 'Sources changed after snapshot validation.' }
            $record = Join-Path $Root ('dev/data-snapshot-'+[DateTime]::UtcNow.ToString('yyyyMMdd-HHmmss')+'-'+[guid]::NewGuid().ToString('N')+'.json')
            Write-AydraText $record $output[0] -New
            Write-Host ('Snapshot: '+$record)
            Write-Host '[PASS] A6_DATA_STATE_SNAPSHOT_RECORDED' -ForegroundColor Green
        }
        if ($ApproveDataChanges) {
            if ($blockers.Count -ne 0 -or $null -eq $centralPending -or $centralPending -ne 0) { throw 'Review refused: structural blocker or pending central migration. No approval written.' }
            if ((Get-AydraDevBuildFingerprint) -cne $Fingerprint -or (Get-AydraDevDataFingerprint) -cne $reviewFingerprint) { throw 'Sources changed during review.' }
            Write-Host 'Review only: confirm source changes manually, make a cold backup before any database write. Pending tenant migrations must use Laravel deployments. Seeders are NOT authorized.' -ForegroundColor Yellow
            if ((Read-Host 'Approve these DEV database source inputs (not execution)? Type APPROVE-DATA') -cne 'APPROVE-DATA') { Write-Host 'Source approval cancelled.'; return }
            if ((Get-AydraDevBuildFingerprint) -cne $Fingerprint -or (Get-AydraDevDataFingerprint) -cne $reviewFingerprint) { throw 'Sources changed after review.' }
            $record = Join-Path $Root 'dev/data-source-review.txt'
            if (Test-Path -LiteralPath $record) { $null = Get-AydraPrivateFile $record }
            Write-AydraText $record $reviewFingerprint
            Write-Host '[PASS] A6_DATA_SOURCE_REVIEW_APPROVED' -ForegroundColor Green
        }
    }
}
