#Requires -Version 5.1
# A6 explicit DEV maintenance. Runs under the launcher's existing operation lock.
function Invoke-AydraMaintenancePhp($Profile,$Plan,[string]$PlanPath,[string]$Repo,[string]$Backup,[string]$Candidate,[string]$Network,[string]$Storage,[string]$Name,[string]$Label,[string]$Target,[string]$RunnerPath,[string]$RunnerHash) {
    if ($Target -cnotin @('clone','dev') -or $Candidate -cnotmatch '^sha256:[0-9a-f]{64}$') { throw 'Invalid A6 execution identity.' }
    $secret = @{}
    foreach ($file in @('application.env','mysql-provisioning.password','redis.password')) {
        $secret[$file] = (Get-AydraPrivateFile (Join-Path $Backup $file)).Path
        if ($secret[$file].Contains(',')) { throw 'Unsupported secret path.' }
    }
    if ($PlanPath.Contains(',') -or $RunnerPath.Contains(',') -or (Get-FileHash -LiteralPath $RunnerPath).Hash.ToLowerInvariant() -cne $RunnerHash) { throw 'Invalid plan/runner path or runner hash.' }
    $dockerArgs = @('run','--rm','--pull','never','--name',$Name,'--label',$Label,'--network',$Network,'--user','82:82','--workdir','/app','--cap-drop','ALL','--security-opt','no-new-privileges:true','--env-file',$secret['application.env'],'--tmpfs','/app/bootstrap/cache:uid=82,gid=82,mode=0750','--mount',"type=volume,src=$Storage,dst=/app/storage,volume-nocopy",'--mount',"type=bind,src=$($secret['mysql-provisioning.password']),dst=/run/secrets/mysql_provisioning_password,readonly",'--mount',"type=bind,src=$($secret['redis.password']),dst=/run/secrets/redis_password,readonly",'--mount',"type=bind,src=$PlanPath,dst=/tmp/a6-plan.json,readonly",'--mount',"type=bind,src=$RunnerPath,dst=/tmp/a6-maintenance.php,readonly")
    foreach ($value in @('APP_ENV=local','AYDRA_ISOLATION_MODE=dev','DB_CONNECTION=mysql','DB_HOST=mysql','DB_PORT=3306','DB_DATABASE=aydra','DB_USERNAME=aydra_dev_provisioning','AYDRA_FINAL_APP_DB_USER=aydra_dev_app','DB_URL=','DB_SOCKET=','AYDRA_DB_SECRET_FILE=/run/secrets/mysql_provisioning_password','REDIS_HOST=redis','REDIS_PORT=6379','REDIS_URL=','REDIS_PREFIX=aydra:dev:','REDIS_PERMISSIONS_PREFIX=aydra:dev:permissions:','HORIZON_PREFIX=aydra:dev:horizon:','MAIL_MAILER=array','MAIL_URL=','AYDRA_GMAIL_SMTP=0','QUEUE_CONNECTION=redis','QUEUE_ACCOUNT_MAIL_CONNECTION=redis','CACHE_STORE=redis','CACHE_LIMITER_STORE=redis-limiter','CACHE_SCHEDULER_STORE=redis-locks','PERMISSION_CACHE_STORE=redis-permissions','SESSION_DRIVER=database','SESSION_COOKIE=aydra_dev_session','AYDRA_REFERENCE_CACHE_DEPLOYMENT=aydra-dev','AYDRA_REFERENCE_CACHE_VALIDATED=false','AYDRA_REFERENCE_CACHE_DIRECT_READS=true','AYDRA_REFERENCE_CACHE_BACKEND=redis','AYDRA_LOCAL_WORKERS=off','VIEW_COMPILED_PATH=/var/cache/aydra/views','APP_DEBUG=false','LOG_CHANNEL=single')) { $dockerArgs += @('--env',$value) }
    $raw = Invoke-AydraDocker -Arguments ($dockerArgs+@('--entrypoint','/usr/local/bin/aydra-with-secrets',$Candidate,'php','/tmp/a6-maintenance.php','/tmp/a6-plan.json',$Target)) -Timeout 3600
    $result = $raw | ConvertFrom-Json -ErrorAction Stop
    if ($result.kind -ceq 'a7_qualification_refused' -and $Target -ceq 'clone' -and $result.run_id -ceq $Plan.run_id) { throw ('A7 clone refused: '+$result.seeder+' / '+$result.reason) }
    if ($result.version -ne 1 -or $result.kind -cne 'a6_maintenance_result' -or $result.run_id -cne $Plan.run_id -or $result.target -cne $Target -or $result.status -cne 'verified' -or $result.server_uuid -cne $Plan.snapshot.server_uuid) { throw 'Invalid A6 execution result.' }
    $wanted = @($Plan.snapshot.databases.aydra.pending | Where-Object { $_ })
    $actual = @($result.central_applied | Where-Object { $_ })
    if (($wanted -join '|') -cne ($actual -join '|')) { throw 'Unexpected central migration result.' }
    if ($Plan.seed_country) {
        if ($result.seed_country.sha256 -cne '70e75c625a527d60ef15f6e9c18900016bb326c1e39a89e2b86219b780c67ee2' -or $result.seed_country.added -lt 0 -or $result.seed_country.after -ne ($result.seed_country.before+$result.seed_country.added)) { throw 'Invalid CountrySeeder result.' }
    } elseif ($null -ne $result.seed_country) { throw 'Unexpected seeder execution.' }
    $wantedSeeds = @($Plan.seed_additive | Where-Object { $_ })
    $actualSeeds = @($result.seed_additive | Where-Object { $_ })
    if ($wantedSeeds.Count -ne $actualSeeds.Count) { throw 'A7 result count mismatch.' }
    for ($i=0; $i -lt $wantedSeeds.Count; $i++) {
        $w=$wantedSeeds[$i]; $a=$actualSeeds[$i]
        if ($a.name -cne $w.name -or $a.sha256 -cne $w.sha256 -or $a.signature -cne $w.signature -or $a.existing_rows_preserved -ne $true -or $a.repeated -ne ($Target -ceq 'clone')) { throw 'A7 invalid result.' }
        $tables = @($a.tables.PSObject.Properties)
        if (-not $tables.Count) { throw 'A7 missing table results.' }
        foreach ($table in $tables) {
            $v=$table.Value
            if ($table.Name -cnotmatch '^aydra\.[A-Za-z0-9_]+$' -or $v.before -lt 0 -or $v.added -lt 0 -or $v.after -ne ($v.before+$v.added)) { throw 'A7 invalid row counts.' }
        }
        Write-Host ('[PASS] A7 '+$a.name+' existing rows preserved; target='+$Target+'; repeat='+$a.repeated) -ForegroundColor Green
    }
    return $result
}

function Invoke-AydraMaintenance($Profile,[string]$Root,[string]$Repo,[switch]$Rehearse,[switch]$Apply,[switch]$SeedCountry,[switch]$SeedAdditive,[switch]$SeedPending,[hashtable]$StartupState) {
    $startup = $null -ne $StartupState
    if ($script:AydraSyncRecoveryHash -and (-not $startup -or -not $StartupState.read_only)) { throw 'Sync recovery cannot execute maintenance.' }
    if ($startup) {
        if (-not $Apply -or -not $SeedPending -or $Rehearse -or $SeedCountry -or $SeedAdditive -or $StartupState.status -cne 'cancelled') { throw 'Invalid A9 maintenance arguments.' }
        Assert-AydraStartupInputs $Repo $StartupState.inputs
    }
    if ($Profile.Mode -cne 'dev' -or -not $Profile.Initialized) { throw 'Initialized DEV profile required.' }
    Assert-AydraNoDevWatcher $Root
    Assert-AydraNoInterruptedSync $Root
    foreach ($name in @('a6-prepare-incomplete.json','a6-maintenance-incomplete.json')) { if (Test-Path -LiteralPath (Join-Path $Root $name)) { throw 'A6 recovery required before maintenance.' } }
    if ((Invoke-AydraDocker @('ps','-q','--filter','label=com.docker.compose.project=aydra-dev')).Trim()) { throw 'Stop DEV before maintenance.' }
    # Reuse the independently checked SQL inventory and all prior snapshot comparisons.
    . (Join-Path $Repo 'deployment/docker/AydraDevPlan.ps1')
    . (Join-Path $Repo 'deployment/docker/AydraDevPrepare.ps1')
    $fingerprint = Get-AydraDevBuildFingerprint
    $outputs = @(Invoke-AydraDevPrepare -Profile $Profile -Root $Root -Repo $Repo -Fingerprint $fingerprint -MaintenancePlan -StartupInspection:$startup)
    $snapshots = @($outputs | Where-Object { $_ -is [pscustomobject] -and $_.kind -ceq 'dev_data_state_snapshot' })
    if ($snapshots.Count -ne 1) { throw 'Maintenance plan cancelled or invalid.' }
    foreach ($item in $outputs) {
        if ($item -is [pscustomobject] -and $item.kind -ceq 'dev_data_state_snapshot') { continue }
        if ($item -isnot [string] -or $item.Trim() -cnotmatch '^[0-9a-f]{12,64}$') { throw 'Unexpected maintenance consultation output.' }
    }
    $snapshot = $snapshots[0]
    $pending = @($snapshot.databases.aydra.pending | Where-Object { $_ })
    $applied = @($snapshot.databases.aydra.applied.PSObject.Properties.Name | Sort-Object)
    foreach ($m in $pending) {
        if ($applied.Count -and [string]::CompareOrdinal($m,$applied[-1]) -le 0) { throw 'Out-of-order central migration requires manual review.' }
        Write-Host "CENTRAL PENDING: $m"
        Write-Host ('  SHA256: '+$snapshot.sources.PSObject.Properties["database/migrations/central/$m.php"].Value)
    }
    foreach ($db in $snapshot.databases.PSObject.Properties) {
        if ($db.Name -cne 'aydra') { foreach ($m in @($db.Value.pending | Where-Object { $_ })) { Write-Host "TENANT PENDING (Laravel deployments only): $($db.Name) / $m" } }
    }
    # A6/A7 use different evidence formats. Never mix central migrations and seeders.
    if ($startup -and $pending.Count) { $SeedPending = $false }
    $a7Selected = @(); $a7Json = $null
    if ($SeedAdditive -or $SeedPending) {
        if ($SeedCountry -or $pending.Count -or ($SeedAdditive -and $SeedPending)) { throw 'A7 requires separate seeding with no pending central migration.' }
        $a7Python = Get-Command python.exe -CommandType Application -ErrorAction Stop | Select-Object -First 1
        $a7Script = Join-Path $Repo 'deployment/docker/AydraSeederPlan.py'
        $a7Args = @('--repo',$Repo)
        if ($SeedPending) { $a7Args += @('--history-dir',$Profile.Directory,'--server',$snapshot.server_uuid) }
        $a7Json = @(& $a7Python.Source -B $a7Script @a7Args)
        if ($LASTEXITCODE -ne 0 -or $a7Json.Count -ne 1) { throw 'A7 source review refused.' }
        $a7Plan = $a7Json[0] | ConvertFrom-Json -ErrorAction Stop
        $a7Selected = @($a7Plan.selected | Where-Object { $_ })
        if ($a7Plan.version -ne 1 -or $a7Selected.Count -gt 26 -or (-not $SeedPending -and $a7Selected.Count -ne 26)) { throw 'A7 invalid seeder plan.' }
        Write-Host ('A7 pending: '+$a7Selected.Count+'; previously executed with same signature: '+@($a7Plan.already_executed | Where-Object { $_ }).Count)
        foreach ($seed in $a7Selected) { Write-Host ('A7 CANDIDATE: '+$seed.name+' / '+$seed.signature) }
        Write-Host ('A7 excluded or unreviewed: '+($a7Plan.unqualified -join ', '))
    }
    $seedPath = 'database/seeders/Central/CountrySeeder.php'
    if ($SeedCountry -and $snapshot.sources.PSObject.Properties[$seedPath].Value -cne '70e75c625a527d60ef15f6e9c18900016bb326c1e39a89e2b86219b780c67ee2') { throw 'CountrySeeder differs from reviewed source; execution refused.' }
    Write-Host ('Central pending: '+$pending.Count+'; CountrySeeder selected: '+[bool]$SeedCountry)
    Write-Host 'Only explicitly selected reviewed seeders; no tenant migrations.'
    if (-not $pending.Count -and -not $SeedCountry -and -not $a7Selected.Count) {
        if ($startup) {
            # Validate prior migration registry, when present, against this fresh SQL observation.
            $history = Join-Path $Profile.Directory 'migration-history.json'
            if (Test-Path -LiteralPath $history) {
                $null = Get-AydraPrivateFile $history
                $raw = $snapshot | ConvertTo-Json -Depth 25 -Compress
                $checkArgs = @('--repo',$Repo,'--root',$Root,'--server',$snapshot.server_uuid,'--check-snapshot')
                if ($script:AydraSyncRecoveryHash) { $checkArgs += @('--sync-recovery-sha',$script:AydraSyncRecoveryHash) }
                $check = @($raw | & $a7Python.Source -B (Join-Path $Repo 'deployment/docker/AydraStartup.py') @checkArgs)
                if ($LASTEXITCODE -ne 0 -or $check.Count -ne 1 -or $check[0] -cne $StartupState.inputs) { throw 'A9 prior migration history check refused.' }
            }
            if ((Get-AydraStartupInputs $Repo $Root $snapshot.server_uuid) -cne $StartupState.inputs -or (Get-AydraDevDataFingerprint) -cne $snapshot.data_fingerprint) { throw 'A9 final source or history check refused.' }
            $StartupState.server = $snapshot.server_uuid
            $StartupState.data_fingerprint = $snapshot.data_fingerprint
            $StartupState.status = 'ready'
        }
        Write-Host '[PASS] A6_MAINTENANCE_NO_WORK' -ForegroundColor Green; return
    }
    if ($startup -and $StartupState.read_only) { throw 'A9 reconciliation requires explicit maintenance. DEV remains stopped.' }
    if ($startup -and [Console]::IsInputRedirected) { throw 'Interactive maintenance confirmation required; DEV remains stopped.' }
    if (-not $Rehearse -and -not $Apply) { Write-Host 'Review only. Use -Rehearse for isolated execution.'; return }
    if ((Read-Host 'Review exact migration files and seeder dependencies. Create portable backup and run only on a fresh clone? Type REHEARSE') -cne 'REHEARSE') { Write-Host 'Rehearsal cancelled.'; return }
    function Assert-A6Sources {
        if ($startup) { Assert-AydraStartupInputs $Repo $StartupState.inputs }
        if ((Get-AydraDevBuildFingerprint) -cne $fingerprint -or (Get-AydraDevDataFingerprint) -cne $snapshot.data_fingerprint) { throw 'Sources changed during maintenance.' }
        if ($SeedAdditive -or $SeedPending) {
            $again = @(& $a7Python.Source -B $a7Script @a7Args)
            if ($LASTEXITCODE -ne 0 -or $again.Count -ne 1 -or $again[0] -cne $a7Json[0]) { throw 'A7 dependency inputs changed.' }
        }
    }
    Assert-A6Sources
    $backup = Backup-AydraProfile $Profile
    Assert-AydraBackupIntegrity -Profile $Profile -BackupDirectory $backup
    $meta = [IO.File]::ReadAllText((Get-AydraPrivateFile (Join-Path $backup 'restore-metadata.json')).Path) | ConvertFrom-Json
    $runId = [guid]::NewGuid().ToString('N')
    $prefix = "aydra-a6-rehearsal-$runId"
    $recordPrefix = Join-Path $Profile.Directory "maintenance-$runId"
    $plan = [ordered]@{version=1;kind='a6_maintenance_plan';run_id=$runId;backup=(Split-Path $backup -Leaf);backup_manifest_sha256=(Get-FileHash -LiteralPath (Join-Path $backup 'backup-manifest.json')).Hash;build_fingerprint=$fingerprint;seed_country=[bool]$SeedCountry;seed_additive=@($a7Selected);snapshot=$snapshot}
    $planPath = "$recordPrefix-plan.json"
    Write-AydraText $planPath ($plan | ConvertTo-Json -Depth 25 -Compress) -New
    $planPath = (Get-AydraPrivateFile $planPath).Path
    $originalPlanHash = (Get-FileHash -LiteralPath $planPath).Hash
    $historyPython = Get-Command python.exe -CommandType Application -ErrorAction Stop | Select-Object -First 1
    $historyScript = Join-Path $Repo 'deployment/docker/AydraMaintenanceHistory.py'
    $historyPath = Join-Path $Profile.Directory 'migration-history.json'
    if (Test-Path -LiteralPath $historyPath) { $null=Get-AydraPrivateFile $historyPath }
    & $historyPython.Source -B $historyScript --plan $planPath --registry $historyPath --check
    if ($LASTEXITCODE -ne 0) { throw 'Existing execution history inconsistent. No maintenance authorized.' }
    $candidateTag = "aydra-dev-web:a6-maintenance-$runId"
    Invoke-AydraDocker -Arguments @('build','--file',(Join-Path $Repo 'deployment/docker/Dockerfile.alpine'),'--target','dev-web','--tag',$candidateTag,$Repo) -Timeout 3600 -Interactive
    $candidate = (Invoke-AydraDocker @('image','inspect',$candidateTag,'--format','{{.Id}}')).Trim()
    if ($candidate -cnotmatch '^sha256:[0-9a-f]{64}$') { throw 'Candidate image identity unavailable.' }
    $runnerSource = Join-Path $Repo 'deployment/docker/AydraMaintenance.php'
    $runnerHash = (Get-FileHash -LiteralPath $runnerSource).Hash.ToLowerInvariant()
    $runnerPath = "$recordPrefix-runner.php"
    [IO.File]::Copy($runnerSource,$runnerPath,$false)
    $runnerPath = (Get-AydraPrivateFile $runnerPath).Path
    if ((Get-FileHash -LiteralPath $runnerPath).Hash.ToLowerInvariant() -cne $runnerHash) { throw 'Maintenance runner copy mismatch.' }
    Assert-A6Sources
    $restoration = Restore-AydraBackupToNewVolumes -Profile $Profile -BackupDirectory $backup
    $token = $restoration.Token
    if ($token -cnotmatch '^[0-9a-f]{32}$') { throw 'Invalid restoration token.' }
    $volumes = Get-AydraRestorationTargets -Mode dev -Token $token
    foreach ($role in @('mysql','redis','storage')) {
        $name = $volumes[$role]
        if ($name -cne $restoration.Volumes.$role -or $name -cne "aydra-restore-test-$token-$role") { throw 'Unexpected clone volume.' }
        $v = @((Invoke-AydraDocker @('volume','inspect',$name)) | ConvertFrom-Json)[0]
        if ($v.Name -cne $name -or $v.Driver -cne 'local' -or $v.Options -or $v.Labels.'aydra.restore-test' -cne $token -or $v.Labels.'aydra.restore-role' -cne $role) { throw 'Clone volume identity mismatch.' }
        if ((Invoke-AydraDocker @('ps','-aq','--filter',"volume=$name")).Trim()) { throw 'Clone volume already attached.' }
    }
    $mysqlArgs = @($meta.engines.mysql.arguments)
    foreach ($arg in $mysqlArgs) { if ($arg -cnotmatch '^--(?:max_connections|innodb_buffer_pool_size|innodb_log_buffer_size|performance_schema_digests_size|performance_schema_events_statements_history_long_size|lower_case_table_names|log_bin_trust_function_creators)=[0-9]+[KMG]?$') { throw 'Unexpected MySQL argument.' } }
    if ('--lower_case_table_names=1' -notin $mysqlArgs) { throw 'MySQL configuration mismatch.' }
    $memory = [string]$meta.engines.redis.maxmemory
    $containerMemory = [long]$meta.engines.redis.container_memory_bytes
    if ($memory -cnotmatch '^[0-9]+(?:kb|mb|gb|k|m|g)?$' -or $containerMemory -le 0) { throw 'Invalid Redis memory.' }
    $secret = @{}
    foreach ($file in @('mysql-root.password','redis.password')) {
        $secret[$file] = (Get-AydraPrivateFile (Join-Path $backup $file)).Path
        if ($secret[$file].Contains(',')) { throw 'Unsupported secret path.' }
    }
    $net = "$prefix-net"; $mysql = "$prefix-mysql"; $redis = "$prefix-redis"; $php = "$prefix-php"
    $label = "aydra.a6-rehearsal=$runId"
    $networkCreated = $false; $created = @()
    try {
        $null = Invoke-AydraDocker @('network','create','--internal','--label',$label,$net)
        $networkCreated = $true
        $n = @((Invoke-AydraDocker @('network','inspect',$net)) | ConvertFrom-Json)[0]
        if (-not $n.Internal -or $n.Labels.'aydra.a6-rehearsal' -cne $runId) { throw 'Network isolation mismatch.' }
        Write-Host '=== START RESTORED MYSQL AND REDIS ==='
        $created += $mysql
        $null = Invoke-AydraDocker -Arguments (@('run','-d','--pull','never','--name',$mysql,'--label',$label,'--network',$net,'--network-alias','mysql','--restart','no','--security-opt','no-new-privileges:true','--mount',"type=volume,src=$($volumes.mysql),dst=/var/lib/mysql,volume-nocopy",'--mount',"type=bind,src=$($secret['mysql-root.password']),dst=/run/secrets/mysql_root_password,readonly",'--env','MYSQL_ROOT_PASSWORD_FILE=/run/secrets/mysql_root_password','--env','MYSQL_ROOT_HOST=localhost',$meta.engines.mysql.image_id)+$mysqlArgs) -Timeout 120
        $startup = 'password=$(cat /run/secrets/redis_password); case "$password" in ""|*[!0-9a-f]*) exit 1 ;; esac; [ "${#password}" -eq 64 ]; hash=$(printf "%s" "$password" | sha256sum); acl=$(mktemp /tmp/aydra-redis.XXXXXX); printf "user default on #%s ~* &* +@all\n" "${hash%% *}" > "$acl"; chown redis:redis "$acl"; exec /usr/local/bin/docker-entrypoint.sh redis-server --aclfile "$acl" --dir /data --appendonly yes --appendfsync everysec --aof-load-truncated no --maxmemory __MEMORY__ --maxmemory-policy noeviction'
        $startup = $startup.Replace('__MEMORY__',$memory)
        $created += $redis
        $null = Invoke-AydraDocker -Arguments @('run','-d','--pull','never','--name',$redis,'--label',$label,'--network',$net,'--network-alias','redis','--restart','no','--security-opt','no-new-privileges:true','--memory',"$containerMemory",'--mount',"type=volume,src=$($volumes.redis),dst=/data,volume-nocopy",'--mount',"type=bind,src=$($secret['redis.password']),dst=/run/secrets/redis_password,readonly",'--entrypoint','/bin/sh',$meta.engines.redis.image_id,'-ec',$startup) -Timeout 120
        function Assert-CloneContainer($name,$role,$destination) {
            $c = @((Invoke-AydraDocker @('inspect','--type','container',$name)) | ConvertFrom-Json)[0]
            $m = @($c.Mounts | Where-Object Type -ceq 'volume')
            if ($c.Config.Labels.'aydra.a6-rehearsal' -cne $runId -or $c.HostConfig.Privileged -or $c.HostConfig.NetworkMode -cne $net -or ($c.HostConfig.PortBindings -and @($c.HostConfig.PortBindings.PSObject.Properties).Count -gt 0) -or $m.Count -ne 1 -or $m[0].Name -cne $volumes[$role] -or $m[0].Destination -cne $destination -or $c.Image -cne $meta.engines.$role.image_id) { throw 'Clone container isolation mismatch.' }
            $nets = @($c.NetworkSettings.Networks.PSObject.Properties.Name)
            if ($nets.Count -ne 1 -or $nets[0] -cne $net -or $c.NetworkSettings.Networks.$net.NetworkID -cne $n.Id) { throw 'Clone network identity mismatch.' }
            return $c
        }
        $null = Assert-CloneContainer $mysql 'mysql' '/var/lib/mysql'
        $null = Assert-CloneContainer $redis 'redis' '/data'
        function Wait-Clone($name,$command,$expected) {
            for ($i=0; $i -lt 90; $i++) {
                try { if ((Invoke-AydraDocker -Arguments @('exec',$name,'sh','-ec',$command) -Timeout 10).Trim() -ceq $expected) { return } } catch {}
                Start-Sleep -Seconds 2
            }
            throw 'Clone engine readiness failed.'
        }
        Wait-Clone $mysql 'MYSQL_PWD="$(cat /run/secrets/mysql_root_password)" mysql --protocol=socket -uroot -Nse "SELECT 1"' '1'
        Wait-Clone $redis 'REDISCLI_AUTH="$(cat /run/secrets/redis_password)" redis-cli --raw ping' 'PONG'
        if ((Invoke-AydraDocker @('ps','-q','--filter','label=com.docker.compose.project=aydra-dev')).Trim()) { throw 'DEV unexpectedly running.' }
        $created += $php
        $cloneResult = Invoke-AydraMaintenancePhp $Profile $plan $planPath $Repo $backup $candidate $net $volumes.storage $php $label 'clone' $runnerPath $runnerHash
    } finally {
        $cleanupFailed = $false
        foreach ($name in @($php,$redis,$mysql)) {
            if ($cleanupFailed -or $name -notin $created) { continue }
            try {
                $ids = (Invoke-AydraDocker @('ps','-aq','--filter',"label=$label",'--filter',"name=^/$name$" )).Trim()
                if (-not $ids) { continue }
                if ($ids -cnotmatch '^[0-9a-f]{12,64}$') { throw 'Ambiguous cleanup target.' }
                $c = @((Invoke-AydraDocker @('inspect','--type','container',$ids)) | ConvertFrom-Json)[0]
                if ($c.Name -cne "/$name" -or $c.Config.Labels.'aydra.a6-rehearsal' -cne $runId) { throw 'Cleanup identity mismatch.' }
                if ($c.State.Running -and $name -ceq $php) { throw 'PHP still executing. Retain clone and inspect.' }
                if ($c.State.Running) { Invoke-AydraDocker -Arguments @('stop','--timeout','-1',$ids) -Timeout 0 -Interactive }
                $c = @((Invoke-AydraDocker @('inspect','--type','container',$ids)) | ConvertFrom-Json)[0]
                if ($c.State.Running -or $c.State.OOMKilled -or $c.State.ExitCode -ne 0) { throw 'Unclean shutdown; retain container.' }
                $null = Invoke-AydraDocker @('rm',$ids)
            } catch { $cleanupFailed = $true; Write-Warning "Inspect retained rehearsal container: $name" }
        }
        if ($networkCreated -and -not $cleanupFailed) {
            try {
                $n = @((Invoke-AydraDocker @('network','inspect',$net)) | ConvertFrom-Json)[0]
                if ($n.Labels.'aydra.a6-rehearsal' -cne $runId -or ($n.Containers -and @($n.Containers.PSObject.Properties).Count -gt 0)) { throw 'Network not empty or label mismatch.' }
                $null = Invoke-AydraDocker @('network','rm',$net)
            } catch { $cleanupFailed = $true; Write-Warning "Inspect retained network: $net" }
        }
        Write-Host "Clone volumes retained: $token"
        Write-Host "Candidate image retained: $candidate"
        if ($cleanupFailed) { throw 'Rehearsal cleanup incomplete; inspect before continuing.' }
    }
    Assert-AydraBackupIntegrity -Profile $Profile -BackupDirectory $backup
    Assert-A6Sources
    if ((Get-FileHash -LiteralPath $planPath).Hash -cne $originalPlanHash) { throw 'Plan changed during rehearsal.' }
    Write-AydraText "$recordPrefix-clone.json" (@{version=1;kind='a6_clone_result';candidate_image=$candidate;runner_sha256=$runnerHash;plan_sha256=(Get-FileHash -LiteralPath $planPath).Hash;result=$cloneResult;recorded_at=[DateTime]::UtcNow.ToString('o')} | ConvertTo-Json -Depth 15 -Compress) -New
    Write-Host '[PASS] A6_MAINTENANCE_CLONE_VALIDATED' -ForegroundColor Green
    if ($a7Selected.Count) { Write-Host '[PASS] A7_ADDITIVE_SEEDERS_CLONE_VALIDATED' -ForegroundColor Green }
    if (-not $Apply) { Write-Host 'Clone only. No live execution history written.'; return }
    # Live application is a separate explicit decision, after successful identical-image rehearsal.
    if ((Read-Host 'Apply the rehearsed operations to REAL DEV, with this verified backup? Type APPLY-DEV') -cne 'APPLY-DEV') { Write-Host 'Live maintenance cancelled; clone record retained.'; return }
    Assert-A6Sources
    Assert-AydraBackupIntegrity -Profile $Profile -BackupDirectory $backup
    if ((Invoke-AydraDocker @('ps','-q','--filter','label=com.docker.compose.project=aydra-dev')).Trim()) { throw 'DEV unexpectedly running.' }
    if ((Get-FileHash -LiteralPath $planPath).Hash -cne $originalPlanHash) { throw 'Plan changed after rehearsal.' }
    & $historyPython.Source -B $historyScript --plan $planPath --registry $historyPath --check
    if ($LASTEXITCODE -ne 0) { throw 'Execution history changed. No live maintenance authorized.' }
    $liveNet = 'aydra-dev_backend'
    $liveNetwork = @((Invoke-AydraDocker @('network','inspect',$liveNet)) | ConvertFrom-Json)[0]
    if (-not $liveNetwork.Internal -or $liveNetwork.Labels.'com.docker.compose.project' -cne 'aydra-dev' -or ($liveNetwork.Containers -and @($liveNetwork.Containers.PSObject.Properties).Count)) { throw 'DEV backend is not isolated and empty.' }
    $live = @{}
    foreach ($role in @('mysql','redis')) {
        $name = "aydra-dev-$role-1"; $c = @((Invoke-AydraDocker @('inspect','--type','container',$name)) | ConvertFrom-Json)[0]
        $dest = if ($role -ceq 'mysql') {'/var/lib/mysql'} else {'/data'}
        $v = @($c.Mounts | Where-Object Type -ceq 'volume')
        $expectedVolume = [string]$meta.volumes.$role
        if ($c.Name -cne "/$name" -or $c.Config.Labels.'com.docker.compose.project' -cne 'aydra-dev' -or $c.Config.Labels.'com.docker.compose.service' -cne $role -or $c.HostConfig.Privileged -or $c.Image -cne $meta.engines.$role.image_id -or $c.State.Status -cne 'exited' -or $c.State.ExitCode -ne 0 -or $c.State.OOMKilled -or $v.Count -ne 1 -or $v[0].Name -cne $expectedVolume -or $v[0].Destination -cne $dest -or ($c.HostConfig.PortBindings -and @($c.HostConfig.PortBindings.PSObject.Properties).Count)) { throw 'Live engine identity mismatch.' }
        if (@($c.NetworkSettings.Networks.PSObject.Properties.Name).Count -ne 1 -or $c.NetworkSettings.Networks.$liveNet.NetworkID -cne $liveNetwork.Id) { throw 'Live engine network mismatch.' }
        $consumers = @((Invoke-AydraDocker @('ps','-aq','--no-trunc','--filter',"volume=$expectedVolume")) -split '\r?\n' | Where-Object { $_ })
        if ($consumers.Count -ne 1 -or $consumers[0] -cne $c.Id) { throw 'Unexpected live engine volume consumer.' }
        $live[$role]=$c.Id
    }
    if ($meta.volumes.storage -cne $Profile.VolumeNames.Storage -or $meta.volumes.storage -cne 'aydra-dev-laravel-storage') { throw 'Live storage identity mismatch.' }
    if ((Invoke-AydraDocker @('ps','-q','--filter',"volume=$($meta.volumes.storage)")).Trim()) { throw 'Live storage in use.' }
    foreach ($file in @('application.env','mysql-root.password','mysql-provisioning.password','redis.password')) {
        if ((Get-FileHash -LiteralPath (Get-AydraPrivateFile (Join-Path $Profile.Directory $file)).Path).Hash -cne (Get-FileHash -LiteralPath (Get-AydraPrivateFile (Join-Path $backup $file)).Path).Hash) { throw 'Private profile changed after backup.' }
    }
    $livePhp = "aydra-a6-maintenance-$runId-php"
    $liveLabel = "aydra.a6-maintenance=$runId"
    $marker = Join-Path $Root 'a6-maintenance-incomplete.json'
    $intent = [ordered]@{version=1;kind='a6_live_intent';mode='dev';run_id=$runId;server_uuid=$snapshot.server_uuid;backup=$backup;plan_sha256=(Get-FileHash -LiteralPath $planPath).Hash;candidate_image=$candidate;runner_sha256=$runnerHash;mysql_id=$live.mysql;redis_id=$live.redis;php_name=$livePhp;network_id=$liveNetwork.Id;created_at=[DateTime]::UtcNow.ToString('o')}
    $intentJson = $intent | ConvertTo-Json -Depth 8 -Compress
    Write-AydraText "$recordPrefix-started.json" $intentJson -New
    Write-AydraText $marker $intentJson -New
    $started = @()
    try {
        foreach ($role in @('mysql','redis')) {
            $started += $role
            $null = Invoke-AydraDocker @('start',$live[$role])
            $ready = $false
            for ($i=0;$i -lt 90;$i++) {
                $c = @((Invoke-AydraDocker @('inspect','--type','container',$live[$role])) | ConvertFrom-Json)[0]
                if ($c.Id -cne $live[$role] -or -not $c.State.Running -or $c.Image -cne $meta.engines.$role.image_id) { throw 'Live engine changed.' }
                if ($c.State.Health.Status -ceq 'healthy') { $ready=$true; break }
                Start-Sleep -Seconds 2
            }
            if (-not $ready) { throw 'Live engine readiness failed.' }
        }
        $server = Get-AydraPlanServer (Get-AydraPlanContainer 'mysql')
        if ($server.Uuid -cne $snapshot.server_uuid -or @(Compare-Object @($server.Schemas | Sort-Object) @($snapshot.databases.PSObject.Properties.Name | Sort-Object) -CaseSensitive).Count) { throw 'Live server identity changed.' }
        $nowNet = @((Invoke-AydraDocker @('network','inspect',$liveNet)) | ConvertFrom-Json)[0]
        if ($nowNet.Id -cne $liveNetwork.Id -or -not $nowNet.Internal -or @(Compare-Object @($live.Values | Sort-Object) @($nowNet.Containers.PSObject.Properties.Name | Sort-Object) -CaseSensitive).Count) { throw 'Unexpected live network consumer.' }
        Assert-A6Sources
        if ((Get-FileHash -LiteralPath $planPath).Hash -cne $intent.plan_sha256) { throw 'Maintenance plan changed.' }
        $liveResult = Invoke-AydraMaintenancePhp $Profile $plan $planPath $Repo $backup $candidate $liveNet $meta.volumes.storage $livePhp $liveLabel 'dev' $runnerPath $runnerHash
        if (($liveResult.business_counts | ConvertTo-Json -Compress) -cne ($cloneResult.business_counts | ConvertTo-Json -Compress)) { throw 'Live selected business counts differ from rehearsed backup.' }
        if ($a7Selected.Count) {
            for ($i=0; $i -lt $a7Selected.Count; $i++) {
                if (($liveResult.seed_additive[$i].tables | ConvertTo-Json -Depth 10 -Compress) -cne ($cloneResult.seed_additive[$i].tables | ConvertTo-Json -Depth 10 -Compress)) { throw 'A7 live seed table counts differ from rehearsal.' }
            }
        }
        # Confirm the final central ledger independently of Laravel, with root read-only SQL.
        $raw = Invoke-AydraRootSql $Profile 'START TRANSACTION READ ONLY; SELECT migration FROM aydra.migrations ORDER BY migration; ROLLBACK;'
        $observed = @($raw -split '\r?\n' | Where-Object { $_ })
        if (@(Compare-Object @($applied + $pending | Sort-Object) @($observed | Sort-Object) -CaseSensitive).Count) { throw 'Central postcondition differs from SQL.' }
    } finally {
        # Never stop a database below an executing maintenance process.
        if ((Invoke-AydraDocker @('ps','-q','--filter',"label=$liveLabel")).Trim()) { throw 'Maintenance PHP may still be running. Leave marker and engines intact; inspect.' }
        foreach ($role in @('redis','mysql')) {
            if ($role -notin $started) { continue }
            $c = @((Invoke-AydraDocker @('inspect','--type','container',$live[$role])) | ConvertFrom-Json)[0]
            if ($c.Id -cne $live[$role] -or $c.Image -cne $meta.engines.$role.image_id) { throw 'Live cleanup identity mismatch.' }
            if ($c.State.Running) { Invoke-AydraDocker -Arguments @('stop','--timeout','-1',$live[$role]) -Timeout 0 -Interactive }
            $c = @((Invoke-AydraDocker @('inspect','--type','container',$live[$role])) | ConvertFrom-Json)[0]
            if ($c.State.Status -cne 'exited' -or $c.State.ExitCode -ne 0 -or $c.State.OOMKilled) { throw 'Live cleanup not graceful. Recovery marker retained.' }
        }
    }
    if ((Invoke-AydraDocker @('ps','-q','--filter','label=com.docker.compose.project=aydra-dev')).Trim()) { throw 'DEV not stopped.' }
    Assert-A6Sources
    $completed = [ordered]@{version=1;kind='a6_live_completed';intent=$intent;result=$liveResult;recorded_at=[DateTime]::UtcNow.ToString('o')}
    $completedPath = "$recordPrefix-completed.json"
    Write-AydraText $completedPath ($completed | ConvertTo-Json -Depth 15 -Compress) -New
    if ($a7Selected.Count) {
        & $a7Python.Source -B $a7Script --repo $Repo --history-dir $Profile.Directory --server $snapshot.server_uuid --verify-receipt $completedPath
        if ($LASTEXITCODE -ne 0) { throw 'A7 completion receipt verification failed; recovery marker retained.' }
    }
    # Only newly observed central migrations enter the compatible existing registry.
    $python = Get-Command python.exe -CommandType Application -ErrorAction Stop | Select-Object -First 1
    & $python.Source -B (Join-Path $Repo 'deployment/docker/AydraMaintenanceHistory.py') --plan $planPath --completed $completedPath --registry (Join-Path $Profile.Directory 'migration-history.json') --repo $Repo
    if ($LASTEXITCODE -ne 0) { throw 'History commit failed. Marker retained; do not retry blindly.' }
    if ([IO.File]::ReadAllText((Get-AydraPrivateFile $marker).Path).Trim() -cne $intentJson.Trim()) { throw 'Maintenance marker changed.' }
    Remove-Item -LiteralPath $marker -ErrorAction Stop
    if ($a7Selected.Count) { Write-Host '[PASS] A7_LIVE_SEEDER_RECEIPTS_RECORDED' -ForegroundColor Green }
    if ($startup) { $StartupState.status = if ($pending.Count) { 'central_applied' } else { 'seeders_applied' } }
    Write-Host '[PASS] A6_MAINTENANCE_DEV_VALIDATED' -ForegroundColor Green
    Write-Host 'DEV remains stopped. Review/approve data sources before starting. Tenant migrations remain in Laravel deployments.'
}
