#Requires -Version 5.1
# All engine calls use the local Docker Desktop Linux engine. No ambient Compose inputs.
function ConvertTo-AydraArgument([string]$Value) {
    if ($Value -match '[\r\n\x00]') { throw 'Invalid command argument.' }
    '"' + (($Value -replace '(\\*)"', '$1$1\"') -replace '(\\+)$', '$1$1') + '"'
}
# AYDRA_BUILD_PROGRESS_V1
function Read-AydraBuildProgress {
    param([Diagnostics.Process]$Process,[int]$Timeout)
    $clock = [Diagnostics.Stopwatch]::StartNew()
    $buffers = @((New-Object Text.StringBuilder), (New-Object Text.StringBuilder))
    $reads = @($Process.StandardOutput.ReadLineAsync(), $Process.StandardError.ReadLineAsync())
    $lastNotice = 0
    $lastStep = ''
    Write-Host 'Docker build: monitoring progress (details withheld).' -ForegroundColor Cyan
    while ($null -ne $reads[0] -or $null -ne $reads[1]) {
        if ($Timeout -gt 0 -and $clock.Elapsed.TotalSeconds -ge $Timeout) {
            if (-not $Process.HasExited) { $Process.Kill() }
            throw 'Docker command timed out.'
        }
        $activity = $false
        for ($i = 0; $i -lt 2; $i++) {
            if ($null -eq $reads[$i] -or -not $reads[$i].IsCompleted) { continue }
            $line = $reads[$i].GetAwaiter().GetResult()
            if ($null -eq $line) { $reads[$i] = $null; continue }
            $activity = $true
            [void]$buffers[$i].AppendLine($line)
            if ($buffers[$i].Length -gt 2097152) {
                [void]$buffers[$i].Remove(0, $buffers[$i].Length - 1048576)
            }
            # Only report known stage names and step numbers. Never print raw build output.
            if ($line -match '^#(\d+)\s+\[(assets|dependencies|php-base|runtime|web|worker|nginx|dev-vite|dev-web|dev-worker|dev-nginx)(?:\s+(\d+/\d+))?[\s\]]') {
                $step = '#'+$Matches[1]+' '+$Matches[2]
                if ($Matches[3]) { $step += ' '+$Matches[3] }
                if ($step -cne $lastStep) {
                    $lastStep = $step
                    Write-Host ('Docker build: '+$step) -ForegroundColor Cyan
                }
            }
            $reads[$i] = if ($i -eq 0) { $Process.StandardOutput.ReadLineAsync() } else { $Process.StandardError.ReadLineAsync() }
        }
        $seconds = [int]$clock.Elapsed.TotalSeconds
        if (($seconds - $lastNotice) -ge 20) {
            Write-Host ("Docker build: {0}s elapsed; last step: {1}" -f $seconds, $(if ($lastStep) { $lastStep } else { 'waiting for output' })) -ForegroundColor DarkCyan
            $lastNotice = $seconds
        }
        if (-not $activity) { Start-Sleep -Milliseconds 150 }
    }
    return @{ Stdout = $buffers[0].ToString(); Stderr = $buffers[1].ToString() }
}
function Invoke-AydraDocker {
    param([Parameter(Mandatory=$true)][string[]]$Arguments,[int]$Timeout=120,[string]$InputText,[switch]$Interactive,[switch]$MaintenanceDiagnostic,[switch]$ClassifyBuildNetwork)
    $start = New-Object Diagnostics.ProcessStartInfo
    $start.FileName = (Get-Command docker.exe -CommandType Application -ErrorAction Stop).Source
    $start.Arguments = (@('--context','desktop-linux') + $Arguments | ForEach-Object { ConvertTo-AydraArgument $_ }) -join ' '
    $start.UseShellExecute = $false
    foreach ($key in @($start.EnvironmentVariables.Keys)) {
        if ($key -match '^(?i:COMPOSE_|AYDRA_|DOCKER_HOST$|DOCKER_CONTEXT$|DOCKER_TLS_VERIFY$|DOCKER_CERT_PATH$)') { $start.EnvironmentVariables.Remove($key) }
    }
    $start.EnvironmentVariables['COMPOSE_DISABLE_ENV_FILE'] = '1'
    if ($ClassifyBuildNetwork) { $start.EnvironmentVariables['BUILDKIT_PROGRESS'] = 'plain' }
    $start.RedirectStandardOutput = -not $Interactive
    $start.RedirectStandardError = -not $Interactive
    $start.RedirectStandardInput = $PSBoundParameters.ContainsKey('InputText')
    $start.CreateNoWindow = -not $Interactive
    $process = New-Object Diagnostics.Process
    $process.StartInfo = $start
    $started=$false
    try {
        if (-not $process.Start()) { throw 'Docker process not started.' }
        $started=$true
        if ($ClassifyBuildNetwork -and -not $Interactive) {
            $capture = Read-AydraBuildProgress -Process $process -Timeout $Timeout
            $out = [pscustomobject]@{ Result = $capture.Stdout }
            $err = [pscustomobject]@{ Result = $capture.Stderr }
        } elseif (-not $Interactive) { $out = $process.StandardOutput.ReadToEndAsync(); $err = $process.StandardError.ReadToEndAsync() }
        if ($start.RedirectStandardInput) { $process.StandardInput.Write($InputText); $process.StandardInput.Close() }
        if ($Interactive -and $Timeout -eq 0) { $process.WaitForExit() }
        elseif (-not $process.WaitForExit($Timeout * 1000)) { $process.Kill(); throw 'Docker command timed out.' }
        if ($process.ExitCode -ne 0) {
            if ($MaintenanceDiagnostic -and -not $Interactive) {
                $diagnostic = $err.Result.Trim()
                if ($diagnostic -cmatch '^A6 TypeError [A-Za-z0-9_.-]+:[0-9]+ return expected=[?A-Za-z0-9_\\|]+ actual=(null|bool|int|float|string|array|object)( via [A-Za-z0-9_.:-]+(,[A-Za-z0-9_.:-]+)*)?$') {
                    throw ('A6 maintenance failed (exit {0}): {1}' -f $process.ExitCode,$diagnostic)
                }
                if ($diagnostic -cmatch '^A6 maintenance refused: ([A-Za-z_][A-Za-z0-9_\\]*)(?: / (FreePlanUpgrade [a-z ]+))?$') {
                    $detail = $Matches[1]
                    if ($Matches[2]) { $detail += ' / '+$Matches[2] }
                    throw ('A6 maintenance failed (exit {0}): {1}' -f $process.ExitCode,$detail)
                }
            }
            if ($ClassifyBuildNetwork -and -not $Interactive) {
                $buildOutput = $out.Result + "`n" + $err.Result
                if ($buildOutput -match '(?i)(EAI_AGAIN|ECONNRESET|ETIMEDOUT|temporary failure in name resolution|TLS handshake timeout|connection reset by peer|i/o timeout)' -and $buildOutput -notmatch '(?i)(syntax error|compilation failed|ERESOLVE|lock file.*not up to date|authentication required|unauthorized)') {
                    throw 'AYDRA_BUILD_TRANSIENT_NETWORK'
                }
            }
            throw ('Docker command failed (exit {0}). Details withheld to protect credentials.' -f $process.ExitCode)
        }
        if (-not $Interactive) { return $out.Result }
    } finally {
        if ($started -and $Interactive -and -not $process.HasExited) { try { $process.Kill() } catch {} }
        $process.Dispose()
    }
}
function Assert-AydraEngine {
    $endpoint = (Invoke-AydraDocker @('context','inspect','desktop-linux','--format','{{.Endpoints.docker.Host}}')).Trim()
    if ($endpoint -notmatch '^npipe:/+\./pipe/dockerDesktopLinuxEngine$') { throw 'Local Docker Desktop Linux context required.' }
    if ((Invoke-AydraDocker @('info','--format','{{.OSType}}')).Trim() -ne 'linux') { throw 'Linux engine required.' }
    $version = (Invoke-AydraDocker @('compose','version','--short')).Trim()
    if ($version -notmatch '^v?(\d+\.\d+\.\d+)') { throw 'Unrecognized Compose version.' }
    if ([version]$Matches[1] -lt [version]'2.39.0') { throw 'Docker Compose 2.39.0 or newer required.' }
}
function Get-AydraComposeArgs($Profile) {
    $mode = $Profile.Mode
    if ($mode -cnotin @('dev','stable')) { throw 'Unknown mode.' }
    if ($env:COMPOSE_PROJECT_NAME -and $env:COMPOSE_PROJECT_NAME -cne "aydra-$mode") { throw 'Incompatible COMPOSE_PROJECT_NAME.' }
    $directory = [IO.Path]::GetFullPath($Profile.ComposeDirectory)
    $vars = (Get-AydraPrivateFile $Profile.InterpolationFile).Path
    $argsList = @('compose','--project-name',"aydra-$mode",'--project-directory',$directory,'--env-file',$vars)
    $files = @('compose.final.yml',"compose.$mode-isolation.yml","compose.$mode.yml")
    if ($mode -eq 'dev' -and $Profile.SmtpEnabled) { $files += 'compose.smtp.yml' }
    foreach ($file in $files) {
        $path = Join-Path $directory $file
        if (-not [IO.File]::Exists($path)) { throw 'Required Compose file missing.' }
        $argsList += @('-f',$path)
    }
    return $argsList
}
function Invoke-AydraCompose {
    param($Profile,[string[]]$Arguments,[int]$Timeout=120,[string]$InputText,[switch]$Interactive,[switch]$BuildNetworkRetry)
    $call = @{ Arguments = @((Get-AydraComposeArgs $Profile) + $Arguments); Timeout=$Timeout; Interactive=$Interactive }
    if ($PSBoundParameters.ContainsKey('InputText')) { $call.InputText = $InputText }
    if ($BuildNetworkRetry) {
        if ($Profile.Mode -cne 'dev' -or $Arguments[0] -cne 'build' -or $Interactive -or $PSBoundParameters.ContainsKey('InputText')) { throw 'Build retry restricted to noninteractive DEV builds.' }
        $delays = @(5,15,30)
        for ($attempt=0; $attempt -le $delays.Count; $attempt++) {
            try { $null = Invoke-AydraDocker @call -ClassifyBuildNetwork; return }
            catch {
                if ($_.Exception.Message -cne 'AYDRA_BUILD_TRANSIENT_NETWORK' -or $attempt -ge $delays.Count) { throw }
                Write-Warning ('Temporary build network failure; retry in {0}s.' -f $delays[$attempt])
                Start-Sleep -Seconds $delays[$attempt]
            }
        }
    }
    Invoke-AydraDocker @call
}
function Get-AydraInventory {
    $volumes = @((Invoke-AydraDocker @('volume','ls','--format','{{.Name}}')) -split '\r?\n' | Where-Object { $_ })
    $containers = @((Invoke-AydraDocker @('ps','-a','--format','{{.Names}}|{{.Label "com.docker.compose.project"}}')) -split '\r?\n' | Where-Object { $_ })
    $networks = @((Invoke-AydraDocker @('network','ls','--format','{{.Name}}')) -split '\r?\n' | Where-Object { $_ })
    [pscustomobject]@{ Volumes=$volumes; Containers=$containers; Networks=$networks }
}
function Test-AydraProjectExists($Inventory,[string]$Project) {
    @($Inventory.Volumes | Where-Object { $_ -like "$Project-*" }).Count -gt 0 -or
    @($Inventory.Containers | Where-Object { $_ -like "$Project-*" -or $_ -like "*|$Project" }).Count -gt 0 -or
    @($Inventory.Networks | Where-Object { $_ -like "${Project}_*" }).Count -gt 0
}
function Assert-AydraVolumeOwners($Inventory,[string]$Project) {
    foreach ($name in @($Inventory.Volumes | Where-Object { $_ -like "$Project-*" })) {
        if ($Project -eq 'aydra-stable') {
            if ($name -cnotmatch '^aydra-stable-(?:g-[0-9a-f]{8}-)?(?:mysql-data|redis-data|laravel-storage)$') {
                throw 'Unexpected STABLE volume name.'
            }
        }

        $volumeInfo = @(
            (Invoke-AydraDocker @('volume','inspect',$name)) |
                ConvertFrom-Json
        )[0]

        if ($volumeInfo.Driver -cne 'local' -or $volumeInfo.Options) {
            throw 'Unexpected persistent volume driver or options.'
        }

        $owner = $volumeInfo.Labels.'com.docker.compose.project'

        if ($Project -eq 'aydra-stable') {

            $expectedRole = if ($name.EndsWith('-mysql-data')) {
                'mysql-data'
            } elseif ($name.EndsWith('-redis-data')) {
                'redis-data'
            } else {
                'storage'
            }

            if ($volumeInfo.Labels.'com.docker.compose.volume' -cne $expectedRole) {
                throw 'STABLE volume role mismatch.'
            }
        }
        if ($owner -cne $Project) { throw 'Existing volume ownership is not verified.' }
        $consumers = @((Invoke-AydraDocker @('ps','-a','--filter',"volume=$name",'--format','{{.Label "com.docker.compose.project"}}|{{.Names}}')) -split '\r?\n' | Where-Object { $_ })
        foreach ($consumer in $consumers) {
            if (-not $consumer.StartsWith($Project+'|',[StringComparison]::Ordinal)) { throw 'Volume attached to another project.' }
        }
    }
}

function Assert-AydraHistoricalFiles($Inventory,[string]$Directory,$Paths) {
    # The declared historical file set must match the containers that actually exist.
    # A volume-only archive has no container environment to attest; fail closed.
    $containers=@($Inventory.Containers | Where-Object { $_ -like '*|aydra-final' })
    if($containers.Count -eq 0){throw 'Historical volumes without containers: configuration cannot be attested automatically.'}
    $appFile=(Get-AydraPrivateFile (Join-Path $Directory 'application.env')).Path
    $keyLines=@([IO.File]::ReadAllLines($appFile) | Where-Object { $_ -cmatch '^APP_KEY=' })
    if($keyLines.Count -ne 1){throw 'Historical application key invalid.'}
    $roles=@{
        'php-fpm'=@('mysql_app_password','redis_password');horizon=@('mysql_app_password','redis_password');
        scheduler=@('mysql_app_password','redis_password');provisioning=@('mysql_provisioning_password','redis_password');
        mysql=@('mysql_root_password');redis=@('redis_password')
    }
    foreach($service in $roles.Keys){
        $name="aydra-final-$service-1"
        if("$name|aydra-final" -notin $containers){throw 'Historical container inventory incomplete.'}
        if($service -notin @('mysql','redis')){
            $envJson=Invoke-AydraDocker @('inspect',$name,'--format','{{json .Config.Env}}')
            $parsedEnv=$envJson|ConvertFrom-Json
            $entries=@($parsedEnv)
            $actualKeys=@($entries|Where-Object{$_ -cmatch '^APP_KEY='})
            if($actualKeys.Count -ne 1 -or $actualKeys[0] -cne $keyLines[0]){throw 'Historical application file does not match container key.'}
        }
        $parsedMounts=(Invoke-AydraDocker @('inspect',$name,'--format','{{json .Mounts}}'))|ConvertFrom-Json
        $mounts=@($parsedMounts)
        foreach($secret in $roles[$service]){
            $match=@($mounts|Where-Object{$_.Destination -ceq "/run/secrets/$secret"})
            if($match.Count -ne 1 -or $match[0].Type -ne 'bind' -or $match[0].RW -ne $false){throw 'Historical secret mount cannot be attested.'}
            $source=[string]$match[0].Source
            if($source -match '^/(?:run/desktop/mnt/host|host_mnt|mnt)/([a-zA-Z])/(.+)$'){$source=$Matches[1]+':/'+$Matches[2]}
            if($source -notmatch '^[a-zA-Z]:[/\\]'){throw 'Historical Docker mount path is not a recognized Windows path.'}
            $actual=Get-AydraPrivateFile $source;$expected=Get-AydraPrivateFile $Paths[$secret]
            if($actual.Identity -cne $expected.Identity){throw 'Historical secret file does not match container mount.'}
        }
    }
}
