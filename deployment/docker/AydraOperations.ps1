#Requires -Version 5.1
function Assert-AydraPorts($Profile) {
    $listeners = @(Get-NetTCPConnection -State Listen -ErrorAction Stop)
    $pairs = ,@($Profile.Port,80,'nginx')
    if ($Profile.Mode -eq 'dev') { $pairs += ,@(5173,5173,'vite') }
    foreach ($pair in $pairs) {
        if (@($listeners | Where-Object { $_.LocalPort -eq $pair[0] }).Count -eq 0) { continue }
        $project = 'aydra-'+$Profile.Mode
        $mapping = Invoke-AydraDocker @('ps','--filter',"label=com.docker.compose.project=$project",'--filter',"label=com.docker.compose.service=$($pair[2])",'--format','{{.Ports}}')
        if ($mapping -notmatch ('(?:^|,\s*)127\.0\.0\.1:'+$pair[0]+'->'+$pair[1]+'/tcp(?:,|\s|$)')) { throw ('Port {0} already occupied.' -f $pair[0]) }
    }
}
function Assert-AydraProfileSet($Profiles,$Inventory,[string]$HistoricalDirectory) {
    foreach ($profile in $Profiles) {
        Assert-AydraManagedEnv $profile
        if($profile.Initialized){
            $names = Get-AydraVolumeNames `
                -Mode $profile.Mode `
                -Generation $profile.VolumeGeneration

            foreach ($volume in @(
                $names.Mysql,
                $names.Redis,
                $names.Storage
            )) {
                if ($volume -notin $Inventory.Volumes) {
                    throw 'Initialized profile is missing an active persistent volume.'
                }
            }
        }
        # The deterministic interpolation file is regenerated only from the private profile.
        if (Test-Path -LiteralPath $profile.InterpolationFile) { $null=Get-AydraPrivateFile $profile.InterpolationFile }
        Write-AydraInterpolation $profile
    }
    Assert-AydraIsolation -Environments $Profiles -Inventory $Inventory -HistoricalDirectory $HistoricalDirectory
}
function Get-AydraImageSet($Profile) {
    foreach ($kind in @('web','worker','nginx')) {
        $ref = $Profile.Images.$kind
        try { $null=Invoke-AydraDocker @('image','inspect',$ref,'--format','{{.Id}}') }
        catch { Write-Host "Pull $kind" -ForegroundColor Cyan; Invoke-AydraDocker -Arguments @('pull',$ref) -Timeout 1800 -Interactive }
        $revision = (Invoke-AydraDocker @('image','inspect',$ref,'--format','{{index .Config.Labels "org.opencontainers.image.revision"}}')).Trim()
        if ($revision -cne $Profile.Manifest.sha) { throw 'Image revision mismatch.' }
    }
}
function Invoke-AydraRootSql($Profile,[string]$Sql) {
    $cmd = 'export MYSQL_PWD="$(cat /run/secrets/mysql_root_password)"; exec mysql --protocol=socket -uroot --batch --skip-column-names'
    Invoke-AydraCompose -Profile $Profile -Arguments @('exec','-T','mysql','sh','-ec',$cmd) -InputText ($Sql+"`n") -Timeout 120
}
function Initialize-AydraDatabase($Profile) {
    $mode=$Profile.Mode
    $app="aydra_${mode}_app"; $provision="aydra_${mode}_provisioning"
    $appPassword=[IO.File]::ReadAllText((Get-AydraPrivateFile $Profile.ExpectedSecrets.mysql_app_password).Path).TrimEnd("`r","`n")
    $provisionPassword=[IO.File]::ReadAllText((Get-AydraPrivateFile $Profile.ExpectedSecrets.mysql_provisioning_password).Path).TrimEnd("`r","`n")
    if ($appPassword -cnotmatch '^[0-9a-f]{64}$' -or $provisionPassword -cnotmatch '^[0-9a-f]{64}$') { throw 'Unsupported generated MySQL secret.' }
    $existing=(Invoke-AydraRootSql $Profile "SELECT COUNT(*) FROM information_schema.SCHEMATA WHERE SCHEMA_NAME='aydra' OR SCHEMA_NAME LIKE 'boutique\\_%';").Trim()
    if ($existing -ne '0') { throw 'Database already exists. Automatic initialization refused.' }
    $sql=@(
        'CREATE DATABASE `aydra` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;',
        ("CREATE USER '{0}'@'%' IDENTIFIED BY '{1}';" -f $app,$appPassword),
        ("CREATE USER '{0}'@'%' IDENTIFIED BY '{1}';" -f $provision,$provisionPassword),
        ('GRANT SELECT, INSERT, UPDATE, DELETE ON `aydra`.* TO ''{0}''@''%'';' -f $app),
        ('GRANT SELECT, INSERT, UPDATE, DELETE ON `boutique\_%`.* TO ''{0}''@''%'';' -f $app),
        ('GRANT SELECT, INSERT, UPDATE, DELETE, CREATE, ALTER, INDEX, REFERENCES, TRIGGER, DROP ON `aydra`.* TO ''{0}''@''%'';' -f $provision),
        ('GRANT SELECT, INSERT, UPDATE, DELETE, CREATE, ALTER, INDEX, REFERENCES, TRIGGER ON `boutique\_%`.* TO ''{0}''@''%'';' -f $provision)
    ) -join "`n"
    $null=Invoke-AydraRootSql $Profile $sql
    try {
        Write-Host 'Central migrations (new isolated database)' -ForegroundColor Cyan
        $null=Invoke-AydraCompose -Profile $Profile -Arguments @('run','--rm','--no-deps','-T','provisioning','php','artisan','migrate','--path=database/migrations/central','--force','--no-interaction') -Timeout 1800
    } finally {
        $null=Invoke-AydraRootSql $Profile ('REVOKE DROP ON `aydra`.* FROM ''{0}''@''%'';' -f $provision)
    }
    Write-Host 'Initial references and administrator (enter your own email and password)' -ForegroundColor Cyan
    Invoke-AydraCompose -Profile $Profile -Arguments @('run','--rm','--no-deps','provisioning','php','artisan','db:seed','--class=Database\Seeders\Central\DockerInitialSeeder','--force') -Timeout 1800 -Interactive
    Write-AydraText (Join-Path $Profile.Directory 'initialized.json') (@{mode=$mode;created_at=[DateTime]::UtcNow.ToString('o')} | ConvertTo-Json) -New
}
function Start-AydraProfile($Profile,[switch]$Build,[switch]$ValidateCandidate,$StartupProof) {
    if ($null -ne $StartupProof) {
        if ($Profile.Mode -cne 'dev') { throw 'A9 proof is DEV-only.' }
        Assert-AydraStartupProof $StartupProof (Split-Path -Parent $Profile.Directory) $script:AydraRepo
    }
    if ($Profile.Mode -ceq 'dev') { Assert-AydraNoMaintenanceIncident (Split-Path -Parent $Profile.Directory) }
    if ($Profile.Mode -ceq 'dev' -and (Test-Path -LiteralPath (Join-Path (Split-Path -Parent $Profile.Directory) 'a6-prepare-incomplete.json'))) { throw 'Interrupted A6 consultation. Run plan dev -Prepare to recover before starting DEV.' }
    Assert-AydraPorts $Profile
    if (-not $Profile.Initialized) { throw 'Initial installation not completed.' }
    if ($Build -and $Profile.Mode -eq 'dev') {
        $python = Get-Command python.exe -CommandType Application -ErrorAction SilentlyContinue | Select-Object -First 1
        if (-not $python) { throw 'Python is required to verify the DEV rebuild.' }
        $root = Split-Path -Parent $Profile.Directory
        Assert-AydraNoInterruptedSync $root
        if ($script:AydraSyncRecoveryHash -and $null -eq $StartupProof) { throw 'Recovery requires fresh A9 proof.' }
        Write-Host 'Build missing/changed development images (Docker layer cache reused)' -ForegroundColor Cyan
        $services = @('nginx','php-fpm','vite','scheduler','horizon','provisioning')
        Invoke-AydraCompose -Profile $Profile -Arguments (@('build') + $services) -Timeout 3600 -BuildNetworkRetry
        Assert-AydraDevDataReview $root
        # The reconstruction marker belongs to this build. Source/receipt check is read-only.
        if ($null -ne $StartupProof) {
            Assert-AydraStartupInputs $script:AydraRepo $StartupProof.inputs
            if ((Get-AydraDevDataFingerprint) -cne $StartupProof.data_fingerprint) { throw 'A9 data sources changed during rebuild.' }
        }
        $marker = if ($script:AydraSyncRecoveryHash) {
            if ($null -eq $StartupProof) { throw 'Recovery requires fresh A9 proof.' }
            Join-Path $root 'dev-sync-incomplete.json'
        } else { New-AydraDevRebuildMarker $root }
        Stop-AydraDevCodeServices $Profile
        Invoke-AydraCompose -Profile $Profile -Arguments @('up','-d','--wait','--wait-timeout','240','--no-build','mysql','redis') -Timeout 600 -Interactive
        Invoke-AydraCompose -Profile $Profile -Arguments (@('up','-d','--wait','--wait-timeout','240','--no-build','--no-deps','--force-recreate') + $services) -Timeout 600 -Interactive
        Save-AydraDevBuildFingerprint $Profile
        Show-AydraReady $Profile
        if ($null -ne $StartupProof) { Assert-AydraStartupInputs $script:AydraRepo $StartupProof.inputs }
        Complete-AydraDevRebuild $root $marker $python.Source
        return
    }
    if ($ValidateCandidate) {

        if ($Profile.Mode -cne 'stable') {
            throw 'Candidate validation requires STABLE.'
        }

        $project = 'aydra-stable'

        # No workers or HTTP entrypoint may be running.
        foreach ($service in @(
            'nginx','horizon','provisioning','scheduler'
        )) {

            $running = (
                Invoke-AydraDocker @(
                    'ps','-q',
                    '--filter',"label=com.docker.compose.project=$project",
                    '--filter',"label=com.docker.compose.service=$service"
                )
            ).Trim()

            if ($running) {
                throw "Unexpected running service: $service"
            }
        }

        Write-Host 'Starting candidate databases and PHP only.' -ForegroundColor Cyan

        Invoke-AydraCompose `
            -Profile $Profile `
            -Arguments @(
                'up','-d',
                '--wait','--wait-timeout','240',
                '--no-build','--pull','never',
                'mysql','redis','php-fpm'
            ) `
            -Timeout 600 `
            -Interactive

        # Read-only framework and central database checks.

        $null = Invoke-AydraCompose `
            -Profile $Profile `
            -Arguments @(
                'exec','-T','php-fpm',
                '/usr/local/bin/aydra-with-secrets',
                'php','artisan','migrate:status',
                '--no-interaction'
            ) `
            -Timeout 120

        $null = Invoke-AydraCompose `
            -Profile $Profile `
            -Arguments @(
                'exec','-T','php-fpm',
                '/usr/local/bin/aydra-with-secrets',
                'php','artisan','route:list',
                '--json','--no-interaction'
            ) `
            -Timeout 120

        foreach ($service in @(
            'nginx','horizon','provisioning','scheduler'
        )) {

            if ((
                Invoke-AydraDocker @(
                    'ps','-q',
                    '--filter',"label=com.docker.compose.project=$project",
                    '--filter',"label=com.docker.compose.service=$service"
                )
            ).Trim()) {
                throw "Unexpected service started: $service"
            }
        }

        Write-Host 'PASS: candidate framework and database checks.' -ForegroundColor Green
        Write-Host 'Activating HTTP and background workers.'
    }

    $argsList=@('up','-d','--wait','--wait-timeout','240','--no-build')
    if ($Profile.Mode -eq 'stable') { $argsList += @('--pull','never') }
    Invoke-AydraCompose -Profile $Profile -Arguments $argsList -Timeout 600 -Interactive
    Show-AydraReady $Profile
}
function Show-AydraReady($Profile) {
    $expected=@('nginx','php-fpm','mysql','redis','horizon','provisioning','scheduler')
    if ($Profile.Mode -eq 'dev') { $expected += 'vite' }
    $color=if($Profile.Mode -eq 'dev'){'Cyan'}else{'Green'}
    Write-Host "`n=== AYDRA $($Profile.Mode.ToUpperInvariant()) ===" -ForegroundColor $color
    foreach ($service in $expected) {
        $id=(Invoke-AydraCompose -Profile $Profile -Arguments @('ps','-q',$service)).Trim()
        if ($id -notmatch '^[0-9a-f]{12,64}$') { throw "Service unavailable: $service" }
        # V12.3: allow transient healthcheck failures, never accept an unhealthy service.
        $readyTimer = [System.Diagnostics.Stopwatch]::StartNew()
        do {
            $state=(Invoke-AydraDocker @('inspect',$id,'--format','{{.State.Status}}|{{if .State.Health}}{{.State.Health.Status}}{{else}}none{{end}}')).Trim()
            if ($state -in @('running|healthy','running|none')) { break }
            if ($state -notin @('running|starting','running|unhealthy')) {
                throw "Service not ready: $service ($state)"
            }
            if ($readyTimer.Elapsed.TotalSeconds -ge 120) {
                throw "Service not ready: $service ($state; readiness timeout 120s)"
            }
            Start-Sleep -Seconds 3
        } while ($true)
        if ($service -in @('provisioning','scheduler')) {
            # Verify the expected foreground process, not merely the container status.
            $processes=Invoke-AydraCompose -Profile $Profile -Arguments @('top',$service)
            $pattern=if($service -eq 'provisioning'){'queue:work.*central-provisioning'}else{'schedule:work'}
            if ($processes -notmatch $pattern) { throw "Expected process absent: $service" }
        }
        Write-Host ("{0,-18}: {1}" -f $service, $(if($state -eq 'running|healthy'){'READY (healthcheck)'}else{'RUNNING'}))
    }
    # Local health check independent of Windows DNS.
    # Preserve the original Host for Laravel and Tenancy.

    $publicUri = [uri]$Profile.Url

    if (
        -not $publicUri.IsAbsoluteUri -or
        $publicUri.Scheme -cne 'http' -or
        $publicUri.Port -ne [int]$Profile.Port
    ) {
        throw 'Invalid local application URL.'
    }

    $healthUri = 'http://127.0.0.1:' +
        $publicUri.Port + '/up'

    $request = [System.Net.HttpWebRequest]::Create(
        $healthUri
    )

    $request.Host = $publicUri.Authority
    $request.Proxy = $null
    $request.Method = 'GET'
    $request.Timeout = 15000
    $request.ReadWriteTimeout = 15000
    $request.AllowAutoRedirect = $false

    $r = $null

    try {
        $r = $request.GetResponse()

        if ([int]$r.StatusCode -ne 200) {
            throw 'HTTP health check failed.'
        }

    } finally {
        if ($r) {
            $r.Dispose()
        }
    }

    Write-Host 'Local HTTP check: loopback with original Host.'

    if ($Profile.Mode -eq 'dev') {
        $branch=(& git -C $script:AydraRepo branch --show-current); if($LASTEXITCODE -ne 0){throw 'Git branch unavailable.'}
        $sha=(& git -C $script:AydraRepo rev-parse HEAD); if($LASTEXITCODE -ne 0){throw 'Git SHA unavailable.'}
        $dirty=@(& git -C $script:AydraRepo status --porcelain); if($LASTEXITCODE -ne 0){throw 'Git status unavailable.'}
        Write-Host "Source : local / $branch / $sha"
        Write-Host "Uncommitted changes : $($dirty.Count -gt 0)"
    } else {
        Write-Host "Source : GitHub dev / $($Profile.Manifest.sha)"
        Write-Host 'Watch : disabled'
    }
    Write-Host 'ENVIRONMENT OPERATIONAL (HTTP /up = 200)' -ForegroundColor $color
    Write-Host "Application : $($Profile.Url)" -ForegroundColor $color
    Write-Host "Horizon     : $($Profile.Url)/horizon" -ForegroundColor $color
    Write-Host 'Horizon access requires an authorized account.'
}
function Stop-AydraProfile($Profile) {
    # Stop producers first, then long-lived workers, then databases. No down, no deletion.
    $inventory=Get-AydraInventory
    Assert-AydraVolumeOwners $inventory ('aydra-'+$Profile.Mode)
    $project='aydra-'+$Profile.Mode
    foreach ($service in @('nginx','php-fpm','vite','scheduler','horizon','provisioning','redis','mysql')) {
        $ids=@((Invoke-AydraDocker @('ps','-q','--filter',"label=com.docker.compose.project=$project",'--filter',"label=com.docker.compose.service=$service")) -split '\r?\n' | Where-Object { $_ })
        if ($ids.Count -gt 1) { throw 'Multiple containers for one service. Inspect manually.' }
        if ($ids.Count -eq 1) {
            if ($ids[0] -notmatch '^[0-9a-f]{12,64}$') { throw 'Invalid container identity.' }
            $name=(Invoke-AydraDocker @('inspect',$ids[0],'--format','{{.Name}}')).TrimStart('/').Trim()
            if ($name -cne "$project-$service-1") { throw 'Unexpected container name. Refusing stop.' }
            # Infinite graceful timeout: Docker must never force SIGKILL.
            Write-Host "Graceful stop: $service (no forced timeout)"
            $stopArgs=@('stop','--timeout','-1')

            if ($service -in @('horizon','scheduler','provisioning')) {
                $stopArgs += @('--signal','SIGTERM')
            }
            Invoke-AydraDocker -Arguments ($stopArgs+@($ids[0])) -Timeout 0 -Interactive
            if($service -in @('horizon','scheduler','provisioning','mysql','redis')){
                $state=(Invoke-AydraDocker @('inspect',$ids[0],'--format','{{json .State}}')) | ConvertFrom-Json
                if($state.Running -or $state.OOMKilled -or $state.ExitCode -ne 0){throw "Service shutdown not graceful: $service. Remaining services retained; inspect status."}
            }
        }
    }
}
function Get-AydraRestoreMetadata {
    param($Profile)

    $project = 'aydra-' + $Profile.Mode

    $names = Get-AydraVolumeNames `
        -Mode $Profile.Mode `
        -Generation $Profile.VolumeGeneration

    $metadata = [ordered]@{
        schema = 1
        mode = $Profile.Mode
        volume_generation = $Profile.VolumeGeneration
        created_at = [DateTime]::UtcNow.ToString('o')
        engines = [ordered]@{}
        volumes = [ordered]@{
            mysql = $names.Mysql
            redis = $names.Redis
            storage = $names.Storage
        }
    }

    foreach ($service in @('mysql','redis')) {

        $name = "$project-$service-1"

        $info = @(
            (Invoke-AydraDocker @(
                'container','inspect',$name
            )) | ConvertFrom-Json
        )[0]

        if (
            $info.Config.Labels.'com.docker.compose.project' -cne $project -or
            $info.Config.Labels.'com.docker.compose.service' -cne $service
        ) {
            throw 'Database container ownership mismatch.'
        }

        if (
            $info.State.Status -cne 'exited' -or
            $info.State.ExitCode -ne 0 -or
            $info.State.OOMKilled
        ) {
            throw 'Database clean shutdown not confirmed.'
        }

        if ($info.Image -cnotmatch '^sha256:[0-9a-f]{64}$') {
            throw 'Invalid database image identity.'
        }

        $expectedVolume = if ($service -eq 'mysql') {
            $names.Mysql
        } else {
            $names.Redis
        }

        $target = if ($service -eq 'mysql') {
            '/var/lib/mysql'
        } else {
            '/data'
        }

        $mounts = @(
            $info.Mounts | Where-Object {
                $_.Destination -ceq $target
            }
        )

        if (
            $mounts.Count -ne 1 -or
            $mounts[0].Type -cne 'volume' -or
            $mounts[0].Name -cne $expectedVolume
        ) {
            throw 'Database active volume mismatch.'
        }

        $imageInfo = @(
            (Invoke-AydraDocker @(
                'image','inspect',$info.Image
            )) | ConvertFrom-Json
        )[0]

        if ($imageInfo.Id -cne $info.Image) {
            throw 'Database image identity mismatch.'
        }

        $metadata.engines[$service] = [ordered]@{
            image = $info.Config.Image
            image_id = $info.Image
            repo_digests = @($imageInfo.RepoDigests)
            stop_signal = $info.Config.StopSignal
        }

        if ($service -eq 'mysql') {

            $arguments = @($info.Config.Cmd)

            if ('--lower_case_table_names=1' -notin $arguments) {
                throw 'Unsupported MySQL table-name configuration.'
            }

            if (
                @($info.Config.Entrypoint).Count -ne 1 -or
                $info.Config.Entrypoint[0] -cne 'docker-entrypoint.sh'
            ) {
                throw 'Unsupported MySQL entrypoint.'
            }

            foreach ($argument in $arguments) {

                if ($argument -cnotmatch '^--(?:max_connections|innodb_buffer_pool_size|innodb_log_buffer_size|performance_schema_digests_size|performance_schema_events_statements_history_long_size|lower_case_table_names|log_bin_trust_function_creators)=[0-9]+[KMG]?$') {
                    throw 'Unexpected MySQL restoration argument.'
                }
            }

            $metadata.engines[$service]['arguments'] = $arguments

        } else {

            # Do not store credentials or arbitrary executable
            # container commands in the restoration metadata.

            $entrypoint = @($info.Config.Entrypoint)

            if (
                $entrypoint.Count -ne 3 -or
                $entrypoint[0] -cne '/bin/sh' -or
                $entrypoint[1] -cne '-ec'
            ) {
                throw 'Unsupported Redis entrypoint.'
            }

            $startup = [string]$entrypoint[2]

            $normalized = $startup.Replace("`r`n","`n").Trim()

            $pattern = '(?m)--maxmemory\s+([0-9]+(?:kb|mb|gb|k|m|g)?)\s+--maxmemory-policy\s+noeviction'

            $memoryMatch = [regex]::Match(
                $normalized,
                $pattern
            )

            if (
                -not $memoryMatch.Success -or
                $normalized -notmatch '--appendonly yes' -or
                $normalized -notmatch '--appendfsync everysec' -or
                $normalized -notmatch '--aclfile' -or
                $normalized -notmatch 'sha256sum' -or
                $normalized -notmatch '/run/secrets/redis_password'
            ) {
                throw 'Unsupported Redis persistence or authentication configuration.'
            }

            $metadata.engines[$service]['appendonly'] = 'yes'
            $metadata.engines[$service]['appendfsync'] = 'everysec'
            $metadata.engines[$service]['maxmemory'] = $memoryMatch.Groups[1].Value
            $metadata.engines[$service]['maxmemory_policy'] = 'noeviction'
            $metadata.engines[$service]['authentication'] = 'hashed-acl'
            $metadata.engines[$service]['container_memory_bytes'] = [long]$info.HostConfig.Memory
        }
    }

    $worker = @(
        (Invoke-AydraDocker @(
            'image','inspect',$Profile.Images.worker
        )) | ConvertFrom-Json
    )[0]

    if ($worker.Id -cnotmatch '^sha256:[0-9a-f]{64}$') {
        throw 'Invalid backup worker image.'
    }

    $metadata['archive_worker'] = [ordered]@{
        image = $Profile.Images.worker
        image_id = $worker.Id
        repo_digests = @($worker.RepoDigests)
    }

    return $metadata
}

# A6_DEV_PORTABLE_BACKUP_V1
function Get-AydraDevBackupImageRoles($Metadata) {
    if ($Metadata.mode -cne 'dev') { throw 'Portable image backup restricted to DEV.' }
    $roles = [ordered]@{
        worker = [string]$Metadata.archive_worker.image_id
        mysql = [string]$Metadata.engines.mysql.image_id
        redis = [string]$Metadata.engines.redis.image_id
    }
    foreach ($role in $roles.Keys) {
        if ($roles[$role] -cnotmatch '^sha256:[0-9a-f]{64}$') { throw 'Invalid DEV backup image ID.' }
    }
    return $roles
}
function Get-AydraDevBackupImageTag([string]$Directory,[string]$Role) {
    $name = Split-Path $Directory -Leaf
    if ($name -cnotmatch '^backup-[0-9]{8}-[0-9]{6}-[0-9a-f]{8}$' -or $Role -cnotin @('worker','mysql','redis')) { throw 'Invalid DEV image archive identity.' }
    return "aydra-backup-retained:${name}-${Role}"
}
function Find-AydraDevBackupImage([string]$Reference) {
    # Missing image inspection is expected after Docker reset. Any subsequent
    # save/load or exact-ID verification must still succeed or fail closed.
    try { $id = (Invoke-AydraDocker @('image','inspect',$Reference,'--format','{{.Id}}')).Trim() }
    catch { return $null }
    if ($id -cnotmatch '^sha256:[0-9a-f]{64}$') { throw 'Unexpected Docker image identity.' }
    return $id
}
function Export-AydraDevBackupImages([string]$Directory,$Metadata) {
    $roles = Get-AydraDevBackupImageRoles $Metadata
    $tags = @()
    $archive = Join-Path $Directory 'docker-images.tar'
    if (Test-Path -LiteralPath $archive) { throw 'DEV image archive already exists.' }
    foreach ($role in $roles.Keys) {
        $id = $roles[$role]
        if ((Find-AydraDevBackupImage $id) -cne $id) { throw 'Exact DEV backup image missing.' }
        $tag = Get-AydraDevBackupImageTag $Directory $role
        $existing = Find-AydraDevBackupImage $tag
        if ($existing -and $existing -cne $id) { throw 'DEV backup tag collision.' }
        $null = Invoke-AydraDocker @('image','tag',$id,$tag)
        if ((Find-AydraDevBackupImage $tag) -cne $id) { throw 'DEV backup tag verification failed.' }
        $tags += $tag
    }
    Write-Host 'Exporting exact DEV backup images...' -ForegroundColor Cyan
    $null = Invoke-AydraDocker -Arguments (@('image','save','--output',$archive) + $tags) -Timeout 1800
    $private = Get-AydraPrivateFile $archive
    if ((Get-Item -LiteralPath $private.Path).Length -le 0) { throw 'DEV image archive empty.' }
    foreach ($role in $roles.Keys) {
        if ((Find-AydraDevBackupImage (Get-AydraDevBackupImageTag $Directory $role)) -cne $roles[$role]) { throw 'DEV backup image changed during export.' }
    }
    Write-Host '[PASS] A6_DEV_BACKUP_IMAGES_EXPORTED' -ForegroundColor Green
}
function Import-AydraDevBackupImages([string]$Directory,$Metadata,$Manifest) {
    $roles = Get-AydraDevBackupImageRoles $Metadata
    $missing = @($roles.Keys | Where-Object { (Find-AydraDevBackupImage $roles[$_]) -cne $roles[$_] })
    if (-not $missing.Count) { return }
    # Called only after Assert-AydraBackupIntegrity. Legacy backups remain
    # usable with exact local images, but are never silently substituted.
    $entry = @($Manifest.files | Where-Object { $_.path -ceq 'docker-images.tar' })
    if ($entry.Count -ne 1) { throw 'Exact DEV image missing and no verified embedded image archive.' }
    $archive = (Get-AydraPrivateFile (Join-Path $Directory 'docker-images.tar')).Path
    if ((Get-Item -LiteralPath $archive).Length -ne [long]$entry[0].bytes -or (Get-FileHash -LiteralPath $archive -Algorithm SHA256).Hash -ine $entry[0].sha256) { throw 'DEV image archive integrity mismatch.' }
    foreach ($role in $roles.Keys) {
        $tag = Get-AydraDevBackupImageTag $Directory $role
        $existing = Find-AydraDevBackupImage $tag
        if ($existing -and $existing -cne $roles[$role]) { throw 'DEV restore tag collision; refusing image load.' }
    }
    Write-Host 'Loading verified DEV backup images...' -ForegroundColor Cyan
    $null = Invoke-AydraDocker -Arguments @('image','load','--input',$archive) -Timeout 1800
    foreach ($role in $roles.Keys) {
        if ((Find-AydraDevBackupImage $roles[$role]) -cne $roles[$role] -or (Find-AydraDevBackupImage (Get-AydraDevBackupImageTag $Directory $role)) -cne $roles[$role]) { throw 'Exact DEV image unavailable after load.' }
    }
    Write-Host '[PASS] A6_DEV_BACKUP_IMAGES_RELOADED' -ForegroundColor Green
}

# A8: capture the maintenance evidence with a cold DEV backup, not after it.
function Backup-AydraDevHistory($Profile,[string]$Directory) {
    if ($Profile.Mode -cne 'dev') { throw 'DEV history capture only.' }
    $source = $Profile.Directory
    $root = Split-Path -Parent $source
    foreach ($marker in @('dev-sync-incomplete.json','a6-prepare-incomplete.json','a6-maintenance-incomplete.json')) {
        if (Test-Path -LiteralPath (Join-Path $root $marker)) { throw 'Cannot capture history during an unresolved incident.' }
    }
    $dest = Join-Path $Directory 'maintenance-history'
    if (Test-Path -LiteralPath $dest) { throw 'Backup history directory already exists.' }
    Set-AydraPrivateDirectory $dest
    $names = @()
    $starts = @(Get-ChildItem -LiteralPath $source -File -Filter 'maintenance-*-started.json')
    foreach ($item in $starts) {
        if ($item.Name -cnotmatch '^maintenance-[0-9a-f]{32}-started\.json$') { throw 'Invalid maintenance intent filename.' }
        $done = $item.Name.Replace('-started.json','-completed.json')
        if (-not (Test-Path -LiteralPath (Join-Path $source $done) -PathType Leaf)) { throw 'Incomplete maintenance journal; backup history capture refused.' }
    }
    foreach ($item in @(Get-ChildItem -LiteralPath $source -File -Filter 'maintenance-*-completed.json')) {
        if ($item.Name -cnotmatch '^(maintenance-[0-9a-f]{32}-)completed\.json$') { throw 'Invalid completion filename.' }
        $prefix = $Matches[1]
        foreach ($suffix in @('started.json','completed.json','plan.json','clone.json','runner.php')) { $names += "$prefix$suffix" }
    }
    foreach ($item in @(Get-ChildItem -LiteralPath $source -File -Filter 'data-snapshot-*.json')) {
        if ($item.Name -cnotmatch '^data-snapshot-[0-9]{8}-[0-9]{6}-[0-9a-f]{32}\.json$') { throw 'Invalid snapshot filename.' }
        $names += $item.Name
    }
    foreach ($name in @('migration-history.json','data-source-review.txt')) {
        if (Test-Path -LiteralPath (Join-Path $source $name)) { $names += $name }
    }
    $names = @($names | Sort-Object -Unique)
    foreach ($name in $names) {
        $from = (Get-AydraPrivateFile (Join-Path $source $name)).Path
        $to = Join-Path $dest $name
        $hash = (Get-FileHash -LiteralPath $from).Hash
        [IO.File]::Copy($from,$to,$false)
        $null = Get-AydraPrivateFile $to
        if ((Get-FileHash -LiteralPath $to).Hash -cne $hash -or (Get-FileHash -LiteralPath $from).Hash -cne $hash) { throw 'History changed during backup.' }
    }
    $index = [ordered]@{version=1;kind='dev_backup_history';mode='dev';backup=(Split-Path $Directory -Leaf);files=@($names);recorded_at=[DateTime]::UtcNow.ToString('o')}
    Write-AydraText (Join-Path $dest 'history-index.json') ($index | ConvertTo-Json -Depth 5 -Compress) -New
    Write-Host '[PASS] A8_DEV_HISTORY_CAPTURED_IN_BACKUP' -ForegroundColor Green
}

function Backup-AydraProfile($Profile) {
    # Cold physical backup: no application or database processes may write these volumes.
    $project='aydra-'+$Profile.Mode
    $inventory=Get-AydraInventory; Assert-AydraVolumeOwners $inventory $project
    $running=(Invoke-AydraDocker @('ps','-q','--filter',"label=com.docker.compose.project=$project")).Trim()
    if ($running) { throw 'Backup requires a stopped stack.' }
    foreach($worker in @('horizon','provisioning','scheduler')) {
        $workerState=(Invoke-AydraDocker @('inspect',"$project-$worker-1",'--format','{{.State.ExitCode}}')).Trim()
        if($workerState -notin @('0','143')){throw 'Graceful worker shutdown not confirmed.'}
    }
    foreach($service in @('mysql','redis')) {
        $name="$project-$service-1"
        $state=(Invoke-AydraDocker @('inspect',$name,'--format','{{.State.Status}}|{{.State.ExitCode}}')).Trim()
        if($state -cne 'exited|0'){throw 'Database clean shutdown not confirmed.'}
    }
    $restoreMetadata = Get-AydraRestoreMetadata $Profile

    $directory=Join-Path $Profile.Directory ('backup-'+[DateTime]::UtcNow.ToString('yyyyMMdd-HHmmss')+'-'+[guid]::NewGuid().ToString('N').Substring(0,8))
    Set-AydraPrivateDirectory $directory
    if($directory.Contains(',')){throw 'Unsupported backup path.'}
    $activeNames = Get-AydraVolumeNames `
        -Mode $Profile.Mode `
        -Generation $Profile.VolumeGeneration

    $archiveMap = [ordered]@{
        "$project-mysql-data.tar" = $activeNames.Mysql
        "$project-redis-data.tar" = $activeNames.Redis
        "$project-laravel-storage.tar" = $activeNames.Storage
    }

    foreach ($archive in $archiveMap.GetEnumerator()) {
        $volume = $archive.Value
        if($volume -notin $inventory.Volumes){throw 'Missing backup source volume.'}
        if((Invoke-AydraDocker @('ps','-q','--filter',"volume=$volume")).Trim()){throw 'Backup volume still in use.'}
        $target=$archive.Key
        $null=Invoke-AydraDocker -Arguments @('run','--rm','--network','none','--user','0:0','--entrypoint','tar','--mount',"type=volume,src=$volume,dst=/data,readonly",'--mount',"type=bind,src=$directory,dst=/backup",$Profile.Images.worker,'-C','/data','-cf',"/backup/$target",'.') -Timeout 1800
        $null=Invoke-AydraDocker -Arguments @('run','--rm','--network','none','--user','0:0','--entrypoint','tar','--mount',"type=bind,src=$directory,dst=/backup,readonly",$Profile.Images.worker,'-tf',"/backup/$target") -Timeout 1800
        if((Get-Item -LiteralPath (Join-Path $directory $target)).Length -le 0){throw 'Empty backup.'}
    }
    foreach($file in @($Profile.ExpectedEnvFile,$Profile.InterpolationFile,(Join-Path $Profile.Directory 'profile.json'),(Join-Path $Profile.Directory 'initialized.json'))+@($Profile.ExpectedSecrets.Values)) {
        Copy-Item -LiteralPath $file -Destination $directory -ErrorAction Stop
    }
    if($Profile.Mode -eq 'stable') { Copy-Item -LiteralPath $Profile.ComposeDirectory -Destination (Join-Path $directory ('release-'+$Profile.Manifest.sha)) -Recurse -ErrorAction Stop }
    Write-AydraText `
        (Join-Path $directory 'restore-metadata.json') `
        ($restoreMetadata | ConvertTo-Json -Depth 12) -New

    if ($Profile.Mode -ceq 'dev') { Export-AydraDevBackupImages $directory $restoreMetadata }
    if ($Profile.Mode -ceq 'dev') { Backup-AydraDevHistory $Profile $directory }
    $hashes=@(Get-ChildItem -LiteralPath $directory -Recurse -File | ForEach-Object { @{path=$_.FullName.Substring($directory.Length+1);sha256=(Get-FileHash -LiteralPath $_.FullName -Algorithm SHA256).Hash;bytes=$_.Length} })
    $backupManifest = @{schema=2;mode=$Profile.Mode;images=$Profile.Images;files=$hashes}
    if ($Profile.Mode -ceq 'dev') { $backupManifest['portable_images'] = $true }
    Write-AydraText (Join-Path $directory 'backup-manifest.json') ($backupManifest | ConvertTo-Json -Depth 8) -New
    Write-Host "Cold backup created: $directory" -ForegroundColor Green
    Write-Host 'Archive listing and hashes checked; actual restore has not been tested.'
    return $directory
}

# A6_DATA_SOURCE_REVIEW_V1
function Get-AydraDevDataFingerprint {
    $python = Get-Command python.exe -CommandType Application -ErrorAction Stop | Select-Object -First 1
    $result = @(& $python.Source -B (Join-Path $script:AydraRepo 'deployment/docker/AydraDataReview.py') --repo $script:AydraRepo)
    if ($LASTEXITCODE -ne 0 -or $result.Count -ne 1 -or $result[0] -cnotmatch '^[A-F0-9]{64}$') { throw 'DEV data source fingerprint unavailable.' }
    return $result[0]
}
function Assert-AydraDevDataReview([string]$Root) {
    $record = Join-Path $Root 'dev/data-source-review.txt'
    if (-not (Test-Path -LiteralPath $record)) { throw 'DEV data source review missing. Stop DEV; run plan dev -Prepare -ApproveDataChanges.' }
    $approved = [IO.File]::ReadAllText((Get-AydraPrivateFile $record).Path).Trim()
    if ($approved -cnotmatch '^[A-F0-9]{64}$' -or $approved -cne (Get-AydraDevDataFingerprint)) { throw 'DEV data sources changed. Stop DEV; run plan dev -Prepare -ApproveDataChanges.' }
}

function Get-AydraDevBuildFingerprint {
    $python=Get-Command python.exe -CommandType Application -ErrorAction Stop | Select-Object -First 1
    $result=@(& $python.Source (Join-Path $script:AydraRepo 'deployment/docker/AydraSyncDev.py') --repo $script:AydraRepo --build-fingerprint)
    if($LASTEXITCODE -ne 0 -or $result.Count -ne 1 -or $result[0] -cnotmatch '^[A-F0-9]{64}$'){throw 'Unable to verify DEV build inputs.'}
    return $result[0]
}
function Get-AydraDevDeletedFingerprint {
    $deleted = @(& git -C $script:AydraRepo ls-files --deleted -- app routes resources)
    if ($LASTEXITCODE -ne 0) { throw 'Git deletion inventory unavailable.' }
    $bytes = [Text.Encoding]::UTF8.GetBytes(($deleted -join "`n"))
    $sha = [Security.Cryptography.SHA256]::Create()
    try { return ([BitConverter]::ToString($sha.ComputeHash($bytes))).Replace('-', '') }
    finally { $sha.Dispose() }
}
function Save-AydraDevBuildFingerprint($Profile) {
    $file=Join-Path $Profile.Directory 'build-fingerprint.txt'
    if(Test-Path -LiteralPath $file){$null=Get-AydraPrivateFile $file}
    Write-AydraText $file (Get-AydraDevBuildFingerprint)
    $deletedFile=Join-Path $Profile.Directory 'deleted-fingerprint.txt'
    if(Test-Path -LiteralPath $deletedFile){$null=Get-AydraPrivateFile $deletedFile}
    Write-AydraText $deletedFile (Get-AydraDevDeletedFingerprint)
}
function Test-AydraDevBuildNeeded($Profile) {
    $file=Join-Path $Profile.Directory 'build-fingerprint.txt'
    if(-not(Test-Path -LiteralPath $file)){return $true}
    if([IO.File]::ReadAllText((Get-AydraPrivateFile $file).Path) -cne (Get-AydraDevBuildFingerprint)){return $true}
    $deletedFile=Join-Path $Profile.Directory 'deleted-fingerprint.txt'
    if(-not(Test-Path -LiteralPath $deletedFile)){return $true}
    if([IO.File]::ReadAllText((Get-AydraPrivateFile $deletedFile).Path) -cne (Get-AydraDevDeletedFingerprint)){return $true}
    foreach($ref in @($Profile.Images.web,$Profile.Images.worker,$Profile.Images.nginx,'aydra-dev-vite:local')) {
        try{$null=Invoke-AydraDocker @('image','inspect',$ref,'--format','{{.Id}}')}catch{return $true}
    }
    $running = @((Invoke-AydraDocker @('ps','--format','{{.Names}}','--filter','label=com.docker.compose.project=aydra-dev')) -split '\r?\n' | Where-Object { $_ })
    $required = @('php-fpm','vite','horizon','provisioning','scheduler')
    if (@($required | Where-Object { $running -notcontains "aydra-dev-$_-1" }).Count -eq 0) {
        $python = Get-Command python.exe -CommandType Application -ErrorAction SilentlyContinue | Select-Object -First 1
        if ($python) {
            $previousPreference = $ErrorActionPreference
            try {
                $ErrorActionPreference = 'Continue'
                & $python.Source -u (Join-Path $script:AydraRepo 'deployment/docker/AydraSyncDev.py') --repo $script:AydraRepo --detect-extra 2>$null
                $exitCode = $LASTEXITCODE
            } finally { $ErrorActionPreference = $previousPreference }
            if ($exitCode -eq 42) { return $true }
            if ($exitCode -ne 0) { throw 'DEV source inventory failed; reconciliation refused.' }
        }
    }
    return $false
}

function Stop-AydraDevCodeServices($Profile) {
    if ($Profile.Mode -cne 'dev') { throw 'Source reconciliation is restricted to DEV.' }
    $inventory = Get-AydraInventory
    Assert-AydraVolumeOwners $inventory 'aydra-dev'
    $services = @('nginx','php-fpm','vite','scheduler','horizon','provisioning')
    foreach ($service in $services) {
        $ids = @((Invoke-AydraDocker @('ps','-q','--filter','label=com.docker.compose.project=aydra-dev', '--filter',"label=com.docker.compose.service=$service")) -split '\r?\n' | Where-Object { $_ })
        if ($ids.Count -gt 1) { throw 'Multiple DEV containers for a service.' }
        if ($ids.Count -eq 1) {
            if ($ids[0] -notmatch '^[0-9a-f]{12,64}$') { throw 'Invalid DEV container identity.' }
            $name = (Invoke-AydraDocker @('inspect',$ids[0],'--format','{{.Name}}')).TrimStart('/').Trim()
            if ($name -cne "aydra-dev-$service-1") { throw 'Unexpected DEV container identity.' }
            $stopArgs = @('stop','--timeout','-1')
            if ($service -in @('horizon','scheduler','provisioning')) { $stopArgs += @('--signal','SIGTERM') }
            Invoke-AydraDocker -Arguments ($stopArgs + @($ids[0])) -Timeout 0 -Interactive
            if ($service -in @('horizon','scheduler','provisioning')) {
                $state = (Invoke-AydraDocker @('inspect',$ids[0],'--format','{{json .State}}')) | ConvertFrom-Json
                if ($state.Running -or $state.OOMKilled -or $state.ExitCode -ne 0) { throw "DEV worker shutdown not graceful: $service" }
            }
        }
    }
}

function New-AydraDevRebuildMarker([string]$Root) {
    $marker = Join-Path $Root 'dev-sync-incomplete.json'
    $batch = @{mode='dev';pid=$PID;started_at=[DateTimeOffset]::UtcNow.ToUnixTimeSeconds();batch_id=[guid]::NewGuid().ToString('N');phase='reconstruction';services=@('php-fpm','vite','scheduler','horizon','provisioning')}
    Write-AydraText $marker ($batch | ConvertTo-Json -Compress) -New
    return $marker
}

function Complete-AydraDevRebuild([string]$Root,[string]$Marker,[string]$Python) {
    if ($Marker -cne (Join-Path $Root 'dev-sync-incomplete.json')) { throw 'Invalid DEV reconstruction marker.' }
    & $Python -u (Join-Path $script:AydraRepo 'deployment/docker/AydraSyncDev.py') --repo $script:AydraRepo --verify-rebuilt
    if ($LASTEXITCODE -ne 0) { throw 'DEV reconstruction verification failed; marker retained.' }
    $null = Get-AydraPrivateFile $Marker
    if ($script:AydraSyncRecoveryHash) {
        Assert-AydraNoInterruptedSync $Root
        $data = [IO.File]::ReadAllText($Marker) | ConvertFrom-Json -ErrorAction Stop
        if ($data.batch_id -cnotmatch '^[0-9a-f]{32}$') { throw 'Invalid recovery batch identity.' }
        $archive = Join-Path $Root ('dev-sync-recovered-'+$data.batch_id+'.json')
        if (Test-Path -LiteralPath $archive) { throw 'Recovery archive already exists.' }
        [IO.File]::Move($Marker,$archive)
        $script:AydraSyncRecoveryHash = $null
        Write-Host '[PASS] DEV_SYNC_RECOVERY_COMPLETED' -ForegroundColor Green
    } else {
        Remove-Item -LiteralPath $Marker -Force -ErrorAction Stop
    }
}

function Repair-AydraDevSources($Profile,$Profiles,[string]$Root,[string]$HistoricalDirectory) {
    if (Test-Path -LiteralPath (Join-Path $Root 'a6-prepare-incomplete.json')) { throw 'Interrupted A6 consultation. Recover before rebuilding DEV.' }
    if ($Profile.Mode -cne 'dev') { throw 'Source reconciliation is restricted to DEV.' }
    Assert-AydraNoInterruptedSync $Root
    $inventory = Get-AydraInventory
    Assert-AydraProfileSet $Profiles $inventory $HistoricalDirectory
    # Full stop is required for a fresh independent SQL inventory. No implicit maintenance.
    Stop-AydraProfile $Profile
    $proof = Invoke-AydraStartupMaintenance -Profile $Profile -Root $Root -Repo $script:AydraRepo -ReadOnly
    Start-AydraProfile -Profile $Profile -Build -StartupProof $proof
}

function Assert-AydraNoDevWatcher([string]$Root) {
    $path=Join-Path $Root 'dev-watch.lock'
    if(Test-Path -LiteralPath $path){
        try{$probe=[IO.File]::Open($path,[IO.FileMode]::Open,[IO.FileAccess]::ReadWrite,[IO.FileShare]::None);$probe.Dispose()}
        catch{throw 'DEV synchronization active or lock unavailable: press Ctrl+C in its terminal before this DEV operation.'}
    }
}

# A6_MAINTENANCE_INCIDENT_V1
function Assert-AydraNoMaintenanceIncident([string]$Root) {
    if (-not (Test-Path -LiteralPath (Join-Path $Root 'a6-maintenance-incomplete.json'))) { return }
    if (Test-Path -LiteralPath (Join-Path $Root 'dev-sync-incomplete.json')) { throw 'Interrupted DEV sync and maintenance require separate recovery.' }
    if (Test-Path -LiteralPath (Join-Path $Root 'a6-prepare-incomplete.json')) { throw 'Interrupted DEV preparation requires separate recovery.' }
    $python = Get-Command python.exe -CommandType Application -ErrorAction Stop | Select-Object -First 1
    $inspection = @(& $python.Source -B (Join-Path $script:AydraRepo 'deployment/docker/AydraMaintenanceRecovery.py') --root $Root)
    if ($LASTEXITCODE -ne 0) { throw 'Interrupted DEV maintenance evidence is invalid; marker retained.' }
    try { $report = (($inspection | Where-Object { $_ -notmatch '^\[PASS\]' }) -join "`n") | ConvertFrom-Json -ErrorAction Stop }
    catch { throw 'Interrupted DEV maintenance evidence is invalid; marker retained.' }
    if ($report.state -cne 'completion_recorded_database_recheck_required' -or -not $report.marker_present) {
        throw 'Interrupted DEV maintenance is not a verified completion; automatic retry/rollback refused.'
    }
    . (Join-Path $script:AydraRepo 'deployment/docker/AydraDevPlan.ps1')
    . (Join-Path $script:AydraRepo 'deployment/docker/AydraMaintenance.ps1')
    Invoke-AydraFinalizeFreePlanMaintenance -Root $Root -Repo $script:AydraRepo
}
function Assert-AydraNoInterruptedSync([string]$Root) {
    Assert-AydraNoMaintenanceIncident $Root
    $marker = Join-Path $Root 'dev-sync-incomplete.json'
    if ($script:AydraSyncRecoveryHash) {
        $file = Get-AydraPrivateFile $marker
        if ((Get-FileHash -LiteralPath $file.Path -Algorithm SHA256).Hash.ToLowerInvariant() -cne $script:AydraSyncRecoveryHash) { throw 'DEV recovery marker changed; recovery refused.' }
    } elseif (Test-Path -LiteralPath $marker) {
        throw 'Previous DEV sync batch did not complete. Run dev for controlled recovery. Do not remove the marker blindly.'
    }
}
function Show-AydraDevSyncState([string]$Root) {
    try { Assert-AydraNoDevWatcher $Root; Write-Host 'DEV sync lock: free' }
    catch { Write-Host 'DEV sync lock: held or unavailable' -ForegroundColor Yellow }
    if(Test-Path -LiteralPath (Join-Path $Root 'dev-sync-incomplete.json')) {
        Write-Host 'DEV sync batch marker present: batch running or interrupted.' -ForegroundColor Yellow
    }
    try {
        $processes=@(Get-CimInstance Win32_Process -ErrorAction Stop | Where-Object {
            $_.Name -match '^(python|pythonw|py)(\.exe)?$' -and
            $_.CommandLine -match '(?:AydraSyncDev|AYDRA_SYNC_DEV(?:_V[0-9]+)?)\.py' -and
            $_.CommandLine -match [regex]::Escape($script:AydraRepo)
        })
        foreach($p in $processes){Write-Host "DEV sync process PID: $($p.ProcessId)"}
    } catch { Write-Host 'DEV sync process inventory unavailable.' -ForegroundColor Yellow }
}


function Assert-AydraBackupIntegrity {
    param(
        $Profile,
        [string]$BackupDirectory
    )

    $directory = [IO.Path]::GetFullPath(
        $BackupDirectory
    ).TrimEnd('\')

    $profileDirectory = [IO.Path]::GetFullPath(
        $Profile.Directory
    ).TrimEnd('\')

    if (-not $directory.StartsWith(
        ($profileDirectory + '\'),
        [StringComparison]::OrdinalIgnoreCase
    )) {
        throw 'Backup directory outside managed profile.'
    }

    if ((Split-Path $directory -Parent) -ine $profileDirectory) {
        throw 'Unexpected backup directory.'
    }

    if ((Split-Path $directory -Leaf) -cnotmatch '^backup-[0-9]{8}-[0-9]{6}-[0-9a-f]{8}$') {
        throw 'Invalid backup directory name.'
    }

    $manifestPath = (
        Get-AydraPrivateFile (
            Join-Path $directory 'backup-manifest.json'
        )
    ).Path

    $manifest = [IO.File]::ReadAllText(
        $manifestPath
    ) | ConvertFrom-Json

    if (
        $manifest.mode -cne $Profile.Mode -or
        -not $manifest.files
    ) {
        throw 'Invalid backup manifest.'
    }

    $seen = @{}

    foreach ($entry in $manifest.files) {

        $relative = [string]$entry.path

        if (
            [string]::IsNullOrWhiteSpace($relative) -or
            [IO.Path]::IsPathRooted($relative) -or
            $relative -match '(^|[\\/])\.\.([\\/]|$)' -or
            $relative.Contains(':') -or
            $entry.sha256 -notmatch '^[0-9a-fA-F]{64}$'
        ) {
            throw 'Invalid backup manifest entry.'
        }

        $path = [IO.Path]::GetFullPath(
            (Join-Path $directory $relative)
        )

        if (-not $path.StartsWith(
            ($directory + '\'),
            [StringComparison]::OrdinalIgnoreCase
        )) {
            throw 'Backup path escapes its directory.'
        }

        if ($seen.ContainsKey($path)) {
            throw 'Duplicate backup manifest entry.'
        }

        $privateFile = Get-AydraPrivateFile $path

        $item = Get-Item -LiteralPath $privateFile.Path

        if (
            $null -eq $entry.bytes -or
            $item.Length -ne [long]$entry.bytes
        ) {
            throw 'Backup file size mismatch.'
        }

        $hash = (
            Get-FileHash -LiteralPath $privateFile.Path `
                -Algorithm SHA256
        ).Hash

        if ($hash -ine $entry.sha256) {
            throw 'Backup file hash mismatch.'
        }

        $seen[$path] = $true
    }

    $required = @(
        "aydra-$($Profile.Mode)-mysql-data.tar",
        "aydra-$($Profile.Mode)-redis-data.tar",
        "aydra-$($Profile.Mode)-laravel-storage.tar",
        'application.env',
        'profile.json',
        'initialized.json',
        'mysql-app.password',
        'mysql-root.password',
        'mysql-provisioning.password',
        'redis.password'
    )

    if ($null -ne $manifest.PSObject.Properties['schema']) {

        if ($manifest.schema -ne 2) {
            throw 'Unsupported backup manifest schema.'
        }

        $required += 'restore-metadata.json'
        $required += 'compose.env'
    }

    if ($null -ne $manifest.PSObject.Properties['portable_images']) {
        if ($manifest.portable_images -ne $true -or $manifest.schema -ne 2 -or $Profile.Mode -cne 'dev') { throw 'Invalid portable backup manifest.' }
        $required += 'docker-images.tar'
    }

    if ($Profile.Mode -eq 'stable') {

        $release = 'release-' + $Profile.Manifest.sha

        foreach ($name in @(
            'manifest.json',
            'compose.final.yml',
            'compose.stable-isolation.yml',
            'compose.stable.yml'
        )) {
            $required += "$release\$name"
        }
    }

    foreach ($name in $required) {

        $path = [IO.Path]::GetFullPath(
            (Join-Path $directory $name)
        )

        if (-not $seen.ContainsKey($path)) {
            throw 'Required backup file missing from manifest.'
        }
    }

    $meta = [IO.File]::ReadAllText(
        (Join-Path $directory 'profile.json')
    ) | ConvertFrom-Json

    if ($meta.mode -cne $Profile.Mode) {
        throw 'Backup profile mode mismatch.'
    }

    $savedGeneration = 'default'

    if ($null -ne $meta.PSObject.Properties['volume_generation']) {

        if ($meta.volume_generation -isnot [string]) {
            throw 'Invalid backup generation.'
        }

        $savedGeneration = $meta.volume_generation
    }

    $null = Get-AydraVolumeNames `
        -Mode $Profile.Mode `
        -Generation $savedGeneration

    if ($null -ne $Profile.PSObject.Properties['VolumeGeneration']) {
        if ($savedGeneration -cne $Profile.VolumeGeneration) {
            throw 'Backup volume generation mismatch.'
        }
    }

    if ($Profile.Mode -eq 'stable') {
        if ($meta.sha -cne $Profile.Manifest.sha) {
            throw 'Backup release mismatch.'
        }
    }

    if ($manifest.schema -eq 2) {

        $metadataPath = (
            Get-AydraPrivateFile (
                Join-Path $directory 'restore-metadata.json'
            )
        ).Path

        $restore = [IO.File]::ReadAllText(
            $metadataPath
        ) | ConvertFrom-Json

        if (
            $restore.schema -ne 1 -or
            $restore.mode -cne $Profile.Mode -or
            $restore.volume_generation -cne $savedGeneration
        ) {
            throw 'Restoration metadata mismatch.'
        }

        $expected = Get-AydraVolumeNames `
            -Mode $Profile.Mode `
            -Generation $savedGeneration

        if (
            $restore.volumes.mysql -cne $expected.Mysql -or
            $restore.volumes.redis -cne $expected.Redis -or
            $restore.volumes.storage -cne $expected.Storage
        ) {
            throw 'Restoration volume identity mismatch.'
        }

        foreach ($service in @('mysql','redis')) {

            if ($restore.engines.$service.image_id -cnotmatch '^sha256:[0-9a-f]{64}$') {
                throw 'Invalid restoration engine identity.'
            }
        }

        if ($restore.archive_worker.image_id -cnotmatch '^sha256:[0-9a-f]{64}$') {
            throw 'Invalid restoration worker identity.'
        }

        if (
            '--lower_case_table_names=1' -notin @($restore.engines.mysql.arguments) -or
            $restore.engines.redis.appendonly -cne 'yes' -or
            $restore.engines.redis.appendfsync -cne 'everysec' -or
            $restore.engines.redis.maxmemory_policy -cne 'noeviction' -or
            $restore.engines.redis.authentication -cne 'hashed-acl'
        ) {
            throw 'Unsupported restoration configuration.'
        }

        Write-Host 'Restoration metadata verified.' -ForegroundColor Green
    }

    Write-Host 'Backup integrity verified.' -ForegroundColor Green
}


function Get-AydraRestorationTargets {
    param(
        [ValidateSet('dev','stable')]
        [string]$Mode,

        [string]$Token,

        [string]$StableGeneration
    )

    if ($Token -cnotmatch '^[0-9a-f]{32}$') {
        throw 'Invalid restoration token.'
    }

    if ($StableGeneration) {

        if ($Mode -cne 'stable') {
            throw 'A DEV backup cannot become a STABLE generation.'
        }

        if ($StableGeneration -cnotmatch '^[0-9a-f]{8}$') {
            throw 'Invalid STABLE restoration generation.'
        }

        $names = Get-AydraVolumeNames `
            -Mode stable `
            -Generation $StableGeneration

        return [ordered]@{
            mysql = $names.Mysql
            redis = $names.Redis
            storage = $names.Storage
        }
    }

    $prefix = "aydra-restore-test-$Token"

    return [ordered]@{
        mysql = "$prefix-mysql"
        redis = "$prefix-redis"
        storage = "$prefix-storage"
    }
}

function Restore-AydraBackupToNewVolumes {
    param(
        [Parameter(Mandatory=$true)]$Profile,

        [Parameter(Mandatory=$true)]
        [string]$BackupDirectory,

        [string]$StableGeneration
    )

    Assert-AydraBackupIntegrity `
        -Profile $Profile `
        -BackupDirectory $BackupDirectory

    $directory = [IO.Path]::GetFullPath(
        $BackupDirectory
    )

    if ($directory.Contains(',')) {
        throw 'Unsupported restoration path.'
    }

    $manifest = [IO.File]::ReadAllText(
        (Get-AydraPrivateFile (
            Join-Path $directory 'backup-manifest.json'
        )).Path
    ) | ConvertFrom-Json

    if ($manifest.schema -ne 2) {
        throw 'Restoration requires backup schema 2.'
    }

    $metadata = [IO.File]::ReadAllText(
        (Get-AydraPrivateFile (
            Join-Path $directory 'restore-metadata.json'
        )).Path
    ) | ConvertFrom-Json

    if ($Profile.Mode -ceq 'dev') { Import-AydraDevBackupImages $directory $metadata $manifest }
    $worker = $metadata.archive_worker.image_id

    # Require the exact recorded images locally.
    # Never silently substitute a newer image.

    foreach ($image in @(
        $worker,
        $metadata.engines.mysql.image_id,
        $metadata.engines.redis.image_id
    )) {

        if ($image -cnotmatch '^sha256:[0-9a-f]{64}$') {
            throw 'Invalid restoration image.'
        }

        $actual = (
            Invoke-AydraDocker @(
                'image','inspect',
                $image,
                '--format','{{.Id}}'
            )
        ).Trim()

        if ($actual -cne $image) {
            throw 'Exact restoration image unavailable.'
        }
    }

    $token = [guid]::NewGuid().ToString('N')
    $project = 'aydra-' + $Profile.Mode

    $targets = Get-AydraRestorationTargets `
        -Mode $Profile.Mode `
        -Token $token `
        -StableGeneration $StableGeneration

    if (
        $StableGeneration -and
        $StableGeneration -ceq $Profile.VolumeGeneration
    ) {
        throw 'Active STABLE generation cannot be overwritten.'
    }

    $archives = @{
        mysql = "$project-mysql-data.tar"
        redis = "$project-redis-data.tar"
        storage = "$project-laravel-storage.tar"
    }

    $inventory = Get-AydraInventory
    $created = @()

    foreach ($volume in $targets.Values) {

        if ($volume -in $inventory.Volumes) {
            throw 'Restoration destination already exists.'
        }
    }

    try {

        foreach ($role in $targets.Keys) {

            $volume = $targets[$role]
            $archive = $archives[$role]

            Write-Host "Restoring $role..." `
                -ForegroundColor Cyan

            $null = Get-AydraPrivateFile (
                Join-Path $directory $archive
            )

            # Check that the archive can be read.

            $null = Invoke-AydraDocker -Arguments @(
                'run','--rm',
                '--pull','never',
                '--network','none',
                '--user','0:0',
                '--entrypoint','tar',
                '--mount',"type=bind,src=$directory,dst=/backup,readonly",
                $worker,
                '-tf',"/backup/$archive"
            ) -Timeout 1800

            # Create an entirely new, labelled volume.

            $volumeArgs = @(
                'volume','create',
                '--driver','local',
                '--label',"aydra.restore-test=$token",
                '--label',"aydra.restore-role=$role"
            )

            if ($StableGeneration) {

                $composeRole = switch ($role) {
                    'mysql'   { 'mysql-data' }
                    'redis'   { 'redis-data' }
                    'storage' { 'storage' }
                }

                $volumeArgs += @(
                    '--label','com.docker.compose.project=aydra-stable',
                    '--label',"com.docker.compose.volume=$composeRole",
                    '--label',"aydra.volume-generation=$StableGeneration"
                )
            }

            $result = (
                Invoke-AydraDocker ($volumeArgs + @($volume))
            ).Trim()

            if ($result -cne $volume) {
                throw 'Unexpected restoration volume.'
            }

            $created += $volume

            $info = @(
                (Invoke-AydraDocker @(
                    'volume','inspect',$volume
                )) | ConvertFrom-Json
            )[0]

            if (
                $info.Labels.'aydra.restore-test' -cne $token -or
                $info.Labels.'aydra.restore-role' -cne $role -or
                $info.Driver -cne 'local' -or
                $info.Options
            ) {
                throw 'Restoration volume ownership mismatch.'
            }

            if ($StableGeneration) {

                if (
                    $info.Labels.'com.docker.compose.project' -cne 'aydra-stable' -or
                    $info.Labels.'com.docker.compose.volume' -cne $composeRole -or
                    $info.Labels.'aydra.volume-generation' -cne $StableGeneration
                ) {
                    throw 'STABLE restoration labels mismatch.'
                }
            }

            # Verify that the destination is empty.

            $null = Invoke-AydraDocker -Arguments @(
                'run','--rm',
                '--pull','never',
                '--network','none',
                '--user','0:0',
                '--entrypoint','sh',
                '--mount',"type=volume,src=$volume,dst=/restore,volume-nocopy",
                $worker,
                '-ec','test -z "$(ls -A /restore)"'
            ) -Timeout 120

            # Restore with the archive mounted read-only.

            $null = Invoke-AydraDocker -Arguments @(
                'run','--rm',
                '--pull','never',
                '--network','none',
                '--user','0:0',
                '--entrypoint','tar',
                '--mount',"type=volume,src=$volume,dst=/restore,volume-nocopy",
                '--mount',"type=bind,src=$directory,dst=/backup,readonly",
                $worker,
                '-C','/restore',
                '-xpf',"/backup/$archive"
            ) -Timeout 1800

            # Compare restored files against the archive.

            $null = Invoke-AydraDocker -Arguments @(
                'run','--rm',
                '--pull','never',
                '--network','none',
                '--user','0:0',
                '--entrypoint','tar',
                '--mount',"type=volume,src=$volume,dst=/restore,readonly",
                '--mount',"type=bind,src=$directory,dst=/backup,readonly",
                $worker,
                '-C','/restore',
                '-df',"/backup/$archive"
            ) -Timeout 1800

            Write-Host "PASS : $role restored and compared." `
                -ForegroundColor Green
        }

        Assert-AydraBackupIntegrity `
            -Profile $Profile `
            -BackupDirectory $directory

        return [pscustomobject]@{
            Token = $token
            StableGeneration = $StableGeneration
            BackupDirectory = $directory
            Volumes = [pscustomobject]$targets
            Metadata = $metadata
        }

    } catch {

        Write-Warning 'Restoration incomplete. Created volumes retained.'

        foreach ($volume in $created) {
            Write-Host "Retained volume : $volume"
        }

        throw
    }
}


function Test-AydraRestoredEngines {
    param(
        [Parameter(Mandatory=$true)]$Profile,
        [Parameter(Mandatory=$true)]$Restoration
    )

    $backup = $Restoration.BackupDirectory
    $token = $Restoration.Token

    if ($token -cnotmatch '^[0-9a-f]{32}$') {
        throw 'Invalid restoration token.'
    }

    Assert-AydraBackupIntegrity `
        -Profile $Profile `
        -BackupDirectory $backup

    $manifest = [IO.File]::ReadAllText(
        (Get-AydraPrivateFile (
            Join-Path $backup 'backup-manifest.json'
        )).Path
    ) | ConvertFrom-Json

    if ($manifest.schema -ne 2) {
        throw 'Unsupported restoration backup.'
    }

    $metadata = [IO.File]::ReadAllText(
        (Get-AydraPrivateFile (
            Join-Path $backup 'restore-metadata.json'
        )).Path
    ) | ConvertFrom-Json

    $generation = [string]$Restoration.StableGeneration

    if (
        $generation -and
        $generation -ceq $Profile.VolumeGeneration
    ) {
        throw 'Cannot validate over the active STABLE generation.'
    }

    $expectedTargets = Get-AydraRestorationTargets `
        -Mode $Profile.Mode `
        -Token $token `
        -StableGeneration $generation

    $prefix = "aydra-restore-test-$token"

    $mysql = "$prefix-db"
    $redis = "$prefix-cache"

    $created = @()

    foreach ($role in @('mysql','redis','storage')) {

        $volume = $Restoration.Volumes.$role

        if ($volume -cne $expectedTargets[$role]) {
            throw 'Invalid restoration volume name.'
        }

        $info = @(
            (Invoke-AydraDocker @(
                'volume','inspect',$volume
            )) | ConvertFrom-Json
        )[0]

        if (
            $info.Driver -cne 'local' -or
            $info.Options -or
            $info.Labels.'aydra.restore-test' -cne $token -or
            $info.Labels.'aydra.restore-role' -cne $role
        ) {
            throw 'Restoration volume ownership mismatch.'
        }

        if ($generation) {

            $composeRole = switch ($role) {
                'mysql'   { 'mysql-data' }
                'redis'   { 'redis-data' }
                'storage' { 'storage' }
            }

            if (
                $info.Labels.'com.docker.compose.project' -cne 'aydra-stable' -or
                $info.Labels.'com.docker.compose.volume' -cne $composeRole -or
                $info.Labels.'aydra.volume-generation' -cne $generation
            ) {
                throw 'STABLE restoration volume labels mismatch.'
            }
        }

        if ((
            Invoke-AydraDocker @(
                'ps','-aq','--filter',"volume=$volume"
            )
        ).Trim()) {
            throw 'Restoration volume already attached.'
        }
    }

    $inventory = Get-AydraInventory

    foreach ($name in @($mysql,$redis)) {
        if (@(
            $inventory.Containers | Where-Object {
                ($_ -split '\|')[0] -ceq $name
            }
        ).Count) {
            throw 'Restoration container already exists.'
        }
    }

    foreach ($image in @(
        $metadata.engines.mysql.image_id,
        $metadata.engines.redis.image_id
    )) {

        if ($image -cnotmatch '^sha256:[0-9a-f]{64}$') {
            throw 'Invalid restoration image.'
        }

        $actual = (
            Invoke-AydraDocker @(
                'image','inspect',$image,
                '--format','{{.Id}}'
            )
        ).Trim()

        if ($actual -cne $image) {
            throw 'Exact restoration image unavailable.'
        }
    }

    $mysqlSecret = (
        Get-AydraPrivateFile (
            Join-Path $backup 'mysql-root.password'
        )
    ).Path

    $redisSecret = (
        Get-AydraPrivateFile (
            Join-Path $backup 'redis.password'
        )
    ).Path

    foreach ($path in @($mysqlSecret,$redisSecret)) {
        if ($path.Contains(',')) {
            throw 'Unsupported secret path.'
        }
    }

    $mysqlArgs = @($metadata.engines.mysql.arguments)

    $seenArgs = @{}

    foreach ($argument in $mysqlArgs) {

        if ($argument -cnotmatch '^--(max_connections|innodb_buffer_pool_size|innodb_log_buffer_size|performance_schema_digests_size|performance_schema_events_statements_history_long_size|lower_case_table_names|log_bin_trust_function_creators)=[0-9]+[KMG]?$') {
            throw 'Forbidden MySQL argument.'
        }

        $key = $Matches[1]

        if ($seenArgs.ContainsKey($key)) {
            throw 'Duplicate MySQL argument.'
        }

        $seenArgs[$key] = $true
    }

    if ('--lower_case_table_names=1' -notin $mysqlArgs) {
        throw 'Invalid MySQL table-name configuration.'
    }

    $memory = [string]$metadata.engines.redis.maxmemory

    if ($memory -cnotmatch '^[0-9]+(?:kb|mb|gb|k|m|g)?$') {
        throw 'Invalid Redis memory setting.'
    }

    $containerMemory = [long](
        $metadata.engines.redis.container_memory_bytes
    )

    if ($containerMemory -le 0) {
        throw 'Invalid Redis container memory.'
    }

    function Get-RestoreContainer([string]$Name) {

        $info = @(
            (Invoke-AydraDocker @(
                'container','inspect',$Name
            )) | ConvertFrom-Json
        )[0]

        if (
            $info.Config.Labels.'aydra.restore-test' -cne $token -or
            $info.HostConfig.NetworkMode -cne 'none' -or
            $info.HostConfig.Privileged
        ) {
            throw 'Restoration container isolation mismatch.'
        }

        if (
            $info.HostConfig.PortBindings -and
            $info.HostConfig.PortBindings.PSObject.Properties.Count -gt 0
        ) {
            throw 'Restoration container exposes ports.'
        }

        $role = if ($Name -ceq $mysql) {
            'mysql'
        } elseif ($Name -ceq $redis) {
            'redis'
        } else {
            throw 'Unexpected restoration container.'
        }

        $destination = if ($role -eq 'mysql') {
            '/var/lib/mysql'
        } else {
            '/data'
        }

        $mounts = @(
            $info.Mounts | Where-Object {
                $_.Type -ceq 'volume'
            }
        )

        if (
            $info.Image -cne $metadata.engines.$role.image_id -or
            $mounts.Count -ne 1 -or
            $mounts[0].Destination -cne $destination -or
            $mounts[0].Name -cne $Restoration.Volumes.$role
        ) {
            throw 'Restoration container mount mismatch.'
        }

        return $info
    }

    function Wait-RestoreReady(
        [string]$Name,
        [string]$Command,
        [string]$Expected
    ) {

        for ($i=0; $i -lt 90; $i++) {

            $info = Get-RestoreContainer $Name

            if (-not $info.State.Running) {
                throw "Restored engine stopped: $Name"
            }

            try {

                $result = (
                    Invoke-AydraDocker `
                        -Arguments @(
                            'exec',$Name,
                            'sh','-ec',$Command
                        ) -Timeout 10
                ).Trim()

                if ($result -ceq $Expected) {
                    return
                }

            } catch {
                # Engine may still be loading.
            }

            Start-Sleep -Seconds 2
        }

        throw "Restored engine not ready: $Name"
    }

    function Invoke-RestoreSql([string]$Sql) {

        Invoke-AydraDocker `
            -Arguments @(
                'exec','-i',$mysql,
                'sh','-ec',
                'export MYSQL_PWD="$(cat /run/secrets/mysql_root_password)"; exec mysql --protocol=socket -uroot --batch --skip-column-names'
            ) `
            -InputText ($Sql+"`n") `
            -Timeout 600
    }

    try {

        Write-Host 'Starting isolated restored MySQL...'

        $arguments = @(
            'run','-d',
            '--pull','never',
            '--name',$mysql,
            '--label',"aydra.restore-test=$token",
            '--network','none',
            '--restart','no',
            '--security-opt','no-new-privileges:true',
            '--mount',"type=volume,src=$($Restoration.Volumes.Mysql),dst=/var/lib/mysql,volume-nocopy",
            '--mount',"type=bind,src=$mysqlSecret,dst=/run/secrets/mysql_root_password,readonly",
            '--env','MYSQL_ROOT_PASSWORD_FILE=/run/secrets/mysql_root_password',
            '--env','MYSQL_ROOT_HOST=localhost',
            $metadata.engines.mysql.image_id
        ) + $mysqlArgs

        $null = Invoke-AydraDocker `
            -Arguments $arguments -Timeout 120

        $created += $mysql

        Wait-RestoreReady $mysql `
            'MYSQL_PWD="$(cat /run/secrets/mysql_root_password)" mysql --protocol=socket -uroot -Nse "SELECT 1"' `
            '1'

        Write-Host 'PASS: restored MySQL ready.'

        $sql = @"
SELECT CONCAT(
    'CHECK TABLE ',
    CHAR(96),
    REPLACE(TABLE_SCHEMA,CHAR(96),CONCAT(CHAR(96),CHAR(96))),
    CHAR(96),
    '.',
    CHAR(96),
    REPLACE(TABLE_NAME,CHAR(96),CONCAT(CHAR(96),CHAR(96))),
    CHAR(96),
    ';'
)
FROM information_schema.TABLES
WHERE TABLE_TYPE = 'BASE TABLE'
AND TABLE_SCHEMA NOT IN (
    'mysql','sys','information_schema','performance_schema'
)
ORDER BY TABLE_SCHEMA,TABLE_NAME;
"@

        $commands = @(
            (Invoke-RestoreSql $sql) -split '\r?\n' |
                Where-Object { $_ }
        )

        if ($commands.Count -eq 0) {
            throw 'No restored application tables found.'
        }

        $checked = 0

        foreach ($command in $commands) {

            if ($command -notmatch '^CHECK TABLE ') {
                throw 'Unexpected table-check command.'
            }

            $rows = @(
                (Invoke-RestoreSql $command) -split '\r?\n' |
                    Where-Object { $_ }
            )

            if (
                ($rows -match "`t(?:error|warning)`t") -or
                -not ($rows -match "`tstatus`tOK$")
            ) {
                throw 'Restored table integrity check failed.'
            }

            $checked++
        }

        Write-Host "PASS: $checked application tables checked."

        $users = (
            Invoke-RestoreSql 'SELECT COUNT(*) FROM aydra.users;'
        ).Trim()

        $tenants = (
            Invoke-RestoreSql 'SELECT COUNT(*) FROM aydra.tenants;'
        ).Trim()

        if (
            $users -notmatch '^[0-9]+$' -or
            $tenants -notmatch '^[0-9]+$'
        ) {
            throw 'Invalid restored application counts.'
        }

        Write-Host "Restored users: $users"
        Write-Host "Restored tenants: $tenants"

        # Redis command must stay on one line.

        $startup = 'password=$(cat /run/secrets/redis_password); case "$password" in ""|*[!0-9a-f]*) exit 1 ;; esac; [ "${#password}" -eq 64 ]; hash=$(printf "%s" "$password" | sha256sum); acl=$(mktemp /tmp/aydra-redis.XXXXXX); printf "user default on #%s ~* &* +@all\n" "${hash%% *}" > "$acl"; chown redis:redis "$acl"; exec /usr/local/bin/docker-entrypoint.sh redis-server --aclfile "$acl" --dir /data --appendonly yes --appendfsync everysec --aof-load-truncated no --maxmemory __MEMORY__ --maxmemory-policy noeviction'

        $startup = $startup.Replace('__MEMORY__',$memory)

        Write-Host 'Starting isolated restored Redis...'

        $null = Invoke-AydraDocker `
            -Arguments @(
                'run','-d',
                '--pull','never',
                '--name',$redis,
                '--label',"aydra.restore-test=$token",
                '--network','none',
                '--restart','no',
                '--security-opt','no-new-privileges:true',
                '--memory',"$containerMemory",
                '--mount',"type=volume,src=$($Restoration.Volumes.Redis),dst=/data,volume-nocopy",
                '--mount',"type=bind,src=$redisSecret,dst=/run/secrets/redis_password,readonly",
                '--entrypoint','/bin/sh',
                $metadata.engines.redis.image_id,
                '-ec',$startup
            ) -Timeout 120

        $created += $redis

        Wait-RestoreReady $redis `
            'REDISCLI_AUTH="$(cat /run/secrets/redis_password)" redis-cli --raw ping' `
            'PONG'

        $persistence = Invoke-AydraDocker @(
            'exec',$redis,
            'sh','-ec',
            'REDISCLI_AUTH="$(cat /run/secrets/redis_password)" redis-cli --raw INFO persistence'
        )

        $lines = @(
            $persistence -split '\r?\n' |
                ForEach-Object { $_.Trim() }
        )

        foreach ($expected in @(
            'loading:0',
            'aof_enabled:1',
            'aof_last_write_status:ok',
            'aof_last_bgrewrite_status:ok',
            'rdb_last_bgsave_status:ok'
        )) {

            if ($expected -notin $lines) {
                throw "Redis persistence check failed: $expected"
            }
        }

        Write-Host 'PASS: restored Redis persistence.'

        foreach ($name in @($redis,$mysql)) {

            $null = Get-RestoreContainer $name

            Invoke-AydraDocker `
                -Arguments @(
                    'stop','--timeout','-1',$name
                ) -Timeout 0 -Interactive

            $state = (Get-RestoreContainer $name).State

            if (
                $state.Status -cne 'exited' -or
                $state.ExitCode -ne 0 -or
                $state.OOMKilled
            ) {
                throw 'Restoration engine shutdown failed.'
            }
        }

        foreach ($name in $created) {

            $info = Get-RestoreContainer $name

            if ($info.State.Running) {
                throw 'Running restoration container.'
            }

            $null = Invoke-AydraDocker @('rm',$name)
        }

        Assert-AydraBackupIntegrity `
            -Profile $Profile `
            -BackupDirectory $backup

        return [pscustomobject]@{
            Validated = $true
            Token = $token
            StableGeneration = $generation
            TablesChecked = $checked
            Users = [long]$users
            Tenants = [long]$tenants
            MysqlHealthy = $true
            RedisHealthy = $true
            GracefulShutdown = $true
        }

    } catch {

        Write-Warning 'Restoration validation failed.'

        foreach ($name in $created) {

            try {

                $info = Get-RestoreContainer $name

                if ($info.State.Running) {

                    Invoke-AydraDocker `
                        -Arguments @(
                            'stop','--timeout','-1',$name
                        ) -Timeout 0 -Interactive
                }

            } catch {
                Write-Warning "Inspect retained container: $name"
            }
        }

        Write-Warning 'Restoration resources retained for diagnosis.'

        throw
    }
}

# Inspect critical engines even if Docker already stopped them.
function Assert-AydraStoppedDataServices($Profile) {
    if (-not $Profile.Initialized) { return }
    $project = 'aydra-'+$Profile.Mode
    foreach ($service in @('mysql','redis','scheduler','horizon','provisioning')) {
        $ids = @((Invoke-AydraDocker @('ps','-aq','--no-trunc','--filter',"label=com.docker.compose.project=$project",'--filter',"label=com.docker.compose.service=$service")) -split '\r?\n' | Where-Object { $_ })
        if ($ids.Count -ne 1 -or $ids[0] -cnotmatch '^[0-9a-f]{64}$') { throw "Cannot verify stopped $project $service." }
        $state = (Invoke-AydraDocker @('inspect',$ids[0],'--format','{{json .State}}')) | ConvertFrom-Json
        if ($state.Status -cne 'exited' -or $state.ExitCode -ne 0 -or $state.OOMKilled) { throw "Data retained, but prior shutdown abnormal: $project $service (exit $($state.ExitCode)). Run status; DEV MySQL recovery is handled by dev." }
    }
}
