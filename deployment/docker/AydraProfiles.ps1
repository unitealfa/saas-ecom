#Requires -Version 5.1
function Set-AydraPrivateDirectory([string]$Path) {
    if (-not (Test-Path -LiteralPath $Path)) { New-Item -ItemType Directory -Path $Path -ErrorAction Stop | Out-Null }
    $item = Get-Item -LiteralPath $Path -Force -ErrorAction Stop
    if (-not $item.PSIsContainer) { throw 'Configuration directory invalid.' }
    $cursor = $item
    while ($null -ne $cursor) {
        if (($cursor.Attributes -band [IO.FileAttributes]::ReparsePoint) -ne 0) { throw 'Reparse point in private directory.' }
        $cursor = $cursor.Parent
    }
    $acl = New-Object Security.AccessControl.DirectorySecurity
    $acl.SetAccessRuleProtection($true,$false)
    $sid = [Security.Principal.WindowsIdentity]::GetCurrent().User
    $acl.SetOwner($sid)
    foreach ($identity in @($sid,(New-Object Security.Principal.SecurityIdentifier('S-1-5-18')))) {
        $rule = New-Object Security.AccessControl.FileSystemAccessRule($identity,'FullControl','ContainerInherit,ObjectInherit','None','Allow')
        $acl.AddAccessRule($rule)
    }
    Set-Acl -LiteralPath $Path -AclObject $acl -ErrorAction Stop
}
function Write-AydraText([string]$Path,[string]$Text,[switch]$New) {

    $fullPath = [IO.Path]::GetFullPath($Path)
    $directory = Split-Path $fullPath -Parent

    if (-not (Test-Path -LiteralPath $directory -PathType Container)) {
        throw 'Configuration directory missing.'
    }

    $exists = Test-Path -LiteralPath $fullPath

    if ($New -and $exists) {
        throw 'Refusing to replace an existing configuration.'
    }

    if ($exists) {
        $null = Get-AydraPrivateFile $fullPath
    }

    $token = [guid]::NewGuid().ToString('N')

    $temporary = Join-Path $directory (
        ".aydra-write-$token.tmp"
    )

    $previous = Join-Path $directory (
        ".aydra-write-$token.previous"
    )

    $stream = $null
    $created = $false
    $completed = $false

    try {

        if (Test-Path -LiteralPath $previous) {
            throw 'Unexpected atomic backup path.'
        }

        $stream = [IO.File]::Open(
            $temporary,
            [IO.FileMode]::CreateNew,
            [IO.FileAccess]::Write,
            [IO.FileShare]::None
        )

        $created = $true

        # Verify private permissions before writing data.
        $stream.Dispose()
        $stream = $null

        $null = Get-AydraPrivateFile $temporary

        $bytes = (New-Object Text.UTF8Encoding($false)).GetBytes($Text)

        $stream = [IO.File]::Open(
            $temporary,
            [IO.FileMode]::Open,
            [IO.FileAccess]::Write,
            [IO.FileShare]::None
        )

        $stream.Write($bytes,0,$bytes.Length)
        $stream.Flush($true)
        $stream.Dispose()
        $stream = $null

        if ([IO.File]::ReadAllText($temporary) -cne $Text) {
            throw 'Temporary configuration verification failed.'
        }

        if ($exists) {

            $null = Get-AydraPrivateFile $fullPath

            # Explicit backup path for Windows PowerShell 5.1.
            [IO.File]::Replace(
                $temporary,
                $fullPath,
                $previous
            )

        } else {

            [IO.File]::Move(
                $temporary,
                $fullPath
            )
        }

        $null = Get-AydraPrivateFile $fullPath

        if ([IO.File]::ReadAllText($fullPath) -cne $Text) {
            throw 'Configuration verification failed.'
        }

        $completed = $true

    } finally {

        if ($stream) {
            $stream.Dispose()
        }

        if ($created -and (Test-Path -LiteralPath $temporary)) {

            $null = Get-AydraPrivateFile $temporary

            Remove-Item -LiteralPath $temporary -ErrorAction Stop
        }

        if (Test-Path -LiteralPath $previous) {

            if ($completed) {

                $null = Get-AydraPrivateFile $previous

                Remove-Item -LiteralPath $previous -ErrorAction Stop

            } else {

                Write-Warning 'Atomic replacement backup retained for recovery.'
            }
        }
    }
}
function New-AydraRandom([switch]$Base64) {
    $bytes = New-Object byte[] 32
    $rng = [Security.Cryptography.RandomNumberGenerator]::Create()
    try { $rng.GetBytes($bytes); if ($Base64) { [Convert]::ToBase64String($bytes) } else { -join ($bytes | ForEach-Object { $_.ToString('x2') }) } }
    finally { $rng.Dispose(); [Array]::Clear($bytes,0,$bytes.Length) }
}
function Get-AydraSecretPaths([string]$Directory,[string]$Mode) {
    $paths = @{
        mysql_app_password=(Join-Path $Directory 'mysql-app.password')
        mysql_root_password=(Join-Path $Directory 'mysql-root.password')
        mysql_provisioning_password=(Join-Path $Directory 'mysql-provisioning.password')
        redis_password=(Join-Path $Directory 'redis.password')
    }
    if ($Mode -eq 'dev' -and (Test-AydraDevMailEnabled $Directory)) { $paths.gmail_password = Join-Path $Directory 'gmail.password' }
    return $paths
}
function Test-AydraDevMailEnabled([string]$Directory) {
    $file = Join-Path $Directory 'mail-mode.txt'
    if (-not (Test-Path -LiteralPath $file)) { return $true }
    $value = [IO.File]::ReadAllText((Get-AydraPrivateFile $file).Path).Trim()
    if ($value -cnotin @('gmail','array')) { throw 'Mode de messagerie DEV invalide.' }
    return $value -ceq 'gmail'
}
function Initialize-AydraDevGmailSecret([string]$Directory,[string]$Repo,[switch]$Replace) {
    $path = Join-Path $Directory 'gmail.password'
    if (Test-Path -LiteralPath $path) { $null = Get-AydraPrivateFile $path; if (-not $Replace) { return } }
    $password = $null
    $legacy = Join-Path $Repo '.env'
    if (-not $Replace -and (Test-Path -LiteralPath $legacy -PathType Leaf)) {
        $lines = [IO.File]::ReadAllLines($legacy)
        $users = @($lines | Where-Object { $_ -cmatch '^MAIL_USERNAME=' })
        $passwords = @($lines | Where-Object { $_ -cmatch '^MAIL_PASSWORD=' })
        if ($users.Count -eq 1 -and $users[0] -cmatch '^MAIL_USERNAME=["'']?automatiquexmail@gmail\.com["'']?\s*$' -and $passwords.Count -eq 1) {
            $value = $passwords[0].Substring('MAIL_PASSWORD='.Length).Trim()
            if ($value.Length -ge 2 -and (($value[0] -eq '"' -and $value[$value.Length-1] -eq '"') -or ($value[0] -eq "'" -and $value[$value.Length-1] -eq "'"))) { $value = $value.Substring(1,$value.Length-2) }
            if ($value -and $value -cne 'null' -and $value -notmatch '[\r\n\x00]') { $password = $value }
        }
    }
    if ($password) {
        if ([Console]::IsInputRedirected) { throw 'Une console interactive est nécessaire pour confirmer la réutilisation SMTP.' }
        do { $reuse = Read-Host 'Réutiliser le mot de passe Gmail local ? (O/N)' } while ($reuse -notin @('O','N'))
        if ($reuse -ieq 'N') { $password = $null }
    }
    if ($password) { $password = $password.Replace(' ', '') }
    while ([string]::IsNullOrWhiteSpace($password) -or $password -match '[\r\n\x00]') {
        if ([Console]::IsInputRedirected) { throw 'Mot de passe Gmail absent ; une console interactive est nécessaire.' }
        $secure = Read-Host 'Mot de passe Gmail (mot de passe application)' -AsSecureString
        $ptr = [Runtime.InteropServices.Marshal]::SecureStringToBSTR($secure)
        try { $password = [Runtime.InteropServices.Marshal]::PtrToStringBSTR($ptr).Replace(' ', '') }
        finally { [Runtime.InteropServices.Marshal]::ZeroFreeBSTR($ptr); $secure.Dispose() }
        if ([string]::IsNullOrWhiteSpace($password) -or $password -match '[\r\n\x00]') { Write-Warning 'Mot de passe Gmail invalide ; réessayez.' }
    }
    if ($Replace) { Write-AydraText $path $password } else { Write-AydraText $path $password -New }
}
function Get-AydraRelease {
    # Public repository release metadata contains no credentials. Private images require docker login separately.
    $headers = @{ 'User-Agent'='AydraDocker'; Accept='application/vnd.github+json' }
    $releases = Invoke-RestMethod -Uri 'https://api.github.com/repos/unitealfa/saas-ecom/releases?per_page=100' -Headers $headers -TimeoutSec 30 -ErrorAction Stop
    $release = @($releases) | Where-Object { -not $_.draft -and -not $_.prerelease -and $_.tag_name -cmatch '^aydra-stable-[0-9a-f]{40}$' } | Sort-Object published_at -Descending | Select-Object -First 1
    if (-not $release) { throw 'No validated Aydra release is published yet.' }
    $asset = @($release.assets | Where-Object { $_.name -ceq 'aydra-release.json' })
    if ($asset.Count -ne 1 -or $asset[0].size -gt 16384 -or $asset[0].browser_download_url -notmatch '^https://github\.com/unitealfa/saas-ecom/releases/download/') { throw 'Invalid release manifest asset.' }
    $manifest = Invoke-RestMethod -Uri $asset[0].browser_download_url -Headers $headers -TimeoutSec 30 -ErrorAction Stop
    if ($manifest -is [string]) { $manifest = $manifest | ConvertFrom-Json -ErrorAction Stop }
    Assert-AydraManifest $manifest
    if ($release.tag_name -cne ('aydra-stable-'+$manifest.sha)) { throw 'Release SHA mismatch.' }
    return $manifest
}
function Assert-AydraManifest($Manifest) {
    if ($Manifest.schema -ne 1 -or $Manifest.sha -cnotmatch '^[0-9a-f]{40}$' -or $Manifest.database_fingerprint -cnotmatch '^[0-9a-f]{64}$') { throw 'Unsupported release manifest.' }
    foreach ($kind in @('web','worker','nginx')) {
        if ($Manifest.images.$kind -cnotmatch ("^ghcr\.io/unitealfa/aydra-$kind@sha256:[0-9a-f]{64}$")) { throw 'Invalid stable image reference.' }
    }
    foreach ($file in @('compose.final.yml','compose.stable-isolation.yml','compose.stable.yml')) {
        if ($Manifest.compose.$file -cnotmatch '^[0-9a-f]{64}$') { throw 'Missing Compose file hash.' }
    }
}
function Assert-AydraReleaseAncestry {
    param(
        [string]$Previous,
        [string]$Candidate
    )

    foreach ($sha in @($Previous,$Candidate)) {
        if ($sha -cnotmatch '^[0-9a-f]{40}$') {
            throw 'Invalid release commit identity.'
        }
    }

    if ($Previous -ceq $Candidate) {
        return
    }

    $headers = @{
        'User-Agent' = 'AydraDocker'
        Accept = 'application/vnd.github+json'
    }

    $url = "https://api.github.com/repos/unitealfa/saas-ecom/compare/$Previous...$Candidate"

    $comparison = Invoke-RestMethod `
        -Uri $url `
        -Headers $headers `
        -TimeoutSec 30 `
        -ErrorAction Stop

    if (
        $comparison.status -cne 'ahead' -or
        $comparison.behind_by -ne 0 -or
        $comparison.ahead_by -lt 1 -or
        $comparison.merge_base_commit.sha -cne $Previous
    ) {
        throw 'STABLE downgrade or divergent release refused.'
    }
}

function Save-AydraRelease($Manifest,[string]$Directory) {
    Assert-AydraManifest $Manifest
    $releaseDir = Join-Path $Directory ('release-'+$Manifest.sha)
    if (-not (Test-Path -LiteralPath $releaseDir)) { Set-AydraPrivateDirectory $releaseDir }
    # Fetch only the three recipes from the exact public commit, never from the local working branch.
    foreach ($file in @('compose.final.yml','compose.stable-isolation.yml','compose.stable.yml')) {
        $target = Join-Path $releaseDir $file
        if (-not (Test-Path -LiteralPath $target)) {
            $url = "https://raw.githubusercontent.com/unitealfa/saas-ecom/$($Manifest.sha)/deployment/docker/$file"
            Invoke-WebRequest -UseBasicParsing -Uri $url -OutFile $target -TimeoutSec 30 -ErrorAction Stop
        }
        $null = Get-AydraPrivateFile $target
        if ((Get-FileHash -LiteralPath $target -Algorithm SHA256).Hash.ToLowerInvariant() -cne $Manifest.compose.$file) { throw 'Stable Compose recipe hash mismatch.' }
    }
    $manifestFile = Join-Path $releaseDir 'manifest.json'
    if (-not (Test-Path -LiteralPath $manifestFile)) {
        Write-AydraText $manifestFile ($Manifest | ConvertTo-Json -Depth 8) -New
    } else {
        $cached = [IO.File]::ReadAllText(
            (Get-AydraPrivateFile $manifestFile).Path
        ) | ConvertFrom-Json -ErrorAction Stop

        Assert-AydraManifest $cached

        if (
            $cached.sha -cne $Manifest.sha -or
            $cached.database_fingerprint -cne $Manifest.database_fingerprint
        ) {
            throw 'Cached release identity mismatch.'
        }

        foreach ($kind in @('web','worker','nginx')) {
            if ($cached.images.$kind -cne $Manifest.images.$kind) {
                throw 'Cached release image mismatch.'
            }
        }

        foreach ($name in @(
            'compose.final.yml',
            'compose.stable-isolation.yml',
            'compose.stable.yml'
        )) {
            if ($cached.compose.$name -cne $Manifest.compose.$name) {
                throw 'Cached release recipe mismatch.'
            }
        }
    }
    return $releaseDir
}
function Get-AydraVolumeNames {
    param(
        [ValidateSet('dev','stable')]
        [string]$Mode,

        [string]$Generation = 'default'
    )

    if ($Generation -cne 'default' -and
        $Generation -cnotmatch '^[0-9a-f]{8}$') {
        throw 'Invalid volume generation.'
    }

    if ($Mode -eq 'dev' -and $Generation -cne 'default') {
        throw 'DEV volume generation cannot change.'
    }

    $prefix = "aydra-$Mode"

    if ($Generation -cne 'default') {
        $prefix += "-g-$Generation"
    }

    return [pscustomobject]@{
        Mysql = "$prefix-mysql-data"
        Redis = "$prefix-redis-data"
        Storage = "$prefix-laravel-storage"
    }
}

function Get-AydraProfile([string]$Mode,[string]$Root,[string]$Repo) {
    $directory = Join-Path $Root $Mode
    $file = Join-Path $directory 'profile.json'
    if (-not (Test-Path -LiteralPath $file)) { return }
    $null = Get-AydraPrivateFile $file
    $meta = [IO.File]::ReadAllText($file) | ConvertFrom-Json -ErrorAction Stop
    if ($meta.mode -cne $Mode -or $meta.port -lt 1 -or $meta.port -gt 65535 -or ($Mode -eq 'dev' -and $meta.port -ne 8080)) { throw 'Invalid profile metadata.' }
    $generation = 'default'

    if ($null -ne $meta.PSObject.Properties['volume_generation']) {

        if ($meta.volume_generation -isnot [string]) {
            throw 'Invalid volume generation metadata.'
        }

        $generation = $meta.volume_generation
    }

    $volumeNames = Get-AydraVolumeNames `
        -Mode $Mode `
        -Generation $generation

    $port = [int]$meta.port
    $url = if ($Mode -eq 'dev') { 'http://aydra-dev.localhost:8080' } elseif ($port -eq 80) { 'http://aydra.localhost' } else { "http://aydra.localhost:$port" }
    $composeDirectory = Join-Path $Repo 'deployment/docker'
    $images = [pscustomobject]@{ web='aydra-dev-web:local'; worker='aydra-dev-worker:local'; nginx='aydra-dev-nginx:local' }
    $manifest = $null
    if ($Mode -eq 'stable') {
        if ($meta.sha -cnotmatch '^[0-9a-f]{40}$') { throw 'Invalid stable version.' }
        $composeDirectory = Join-Path $directory ('release-'+$meta.sha)
        $manifestFile = Join-Path $composeDirectory 'manifest.json'
        $null = Get-AydraPrivateFile $manifestFile
        $manifest = [IO.File]::ReadAllText($manifestFile) | ConvertFrom-Json -ErrorAction Stop
        Assert-AydraManifest $manifest
        if ($manifest.sha -cne $meta.sha) { throw 'Stable profile SHA mismatch.' }
        foreach ($recipe in @('compose.final.yml','compose.stable-isolation.yml','compose.stable.yml')) {
            $recipePath = Join-Path $composeDirectory $recipe
            $null = Get-AydraPrivateFile $recipePath
            if ((Get-FileHash -LiteralPath $recipePath -Algorithm SHA256).Hash.ToLowerInvariant() -cne $manifest.compose.$recipe) { throw 'Stable recipe changed.' }
        }
        $images = $manifest.images
    }
    $marker=Join-Path $directory 'initialized.json'
    $initialized=Test-Path -LiteralPath $marker
    if($initialized){
        $data=[IO.File]::ReadAllText((Get-AydraPrivateFile $marker).Path)|ConvertFrom-Json
        if($data.mode -cne $Mode){throw 'Initialization marker invalid.'}
    }
    [pscustomobject]@{Mode=$Mode; Directory=$directory; Port=$port; Url=$url; Images=$images; Manifest=$manifest; ComposeDirectory=$composeDirectory; ExpectedEnvFile=(Join-Path $directory 'application.env'); ExpectedSecrets=(Get-AydraSecretPaths $directory $Mode); SmtpEnabled=($Mode -eq 'dev' -and (Test-AydraDevMailEnabled $directory)); InterpolationFile=(Join-Path $directory 'compose.env'); Initialized=$initialized; VolumeGeneration=$generation; VolumeNames=$volumeNames}
}
function Write-AydraInterpolation($Profile) {
    $mode = $Profile.Mode.ToUpperInvariant()
    $paths = $Profile.ExpectedSecrets
    $values = [ordered]@{
        AYDRA_FINAL_ENV_FILE=$Profile.ExpectedEnvFile
        AYDRA_FINAL_DB_NAME='aydra'
        AYDRA_FINAL_DB_USER="aydra_$($Profile.Mode)_app"
        AYDRA_FINAL_PROVISIONING_DB_USER="aydra_$($Profile.Mode)_provisioning"
        AYDRA_FINAL_WEB_IMAGE=$Profile.Images.web
        AYDRA_FINAL_WORKER_IMAGE=$Profile.Images.worker
        AYDRA_FINAL_NGINX_IMAGE=$Profile.Images.nginx
        AYDRA_FINAL_HTTP_PORT=$Profile.Port
        AYDRA_FINAL_MYSQL_APP_SECRET_FILE=$paths.mysql_app_password
        AYDRA_FINAL_MYSQL_ROOT_SECRET_FILE=$paths.mysql_root_password
        AYDRA_FINAL_MYSQL_PROVISIONING_SECRET_FILE=$paths.mysql_provisioning_password
        AYDRA_FINAL_REDIS_SECRET_FILE=$paths.redis_password
    }
    $values["AYDRA_${mode}_ENV_FILE"]=$Profile.ExpectedEnvFile
    $values["AYDRA_${mode}_MYSQL_APP_SECRET_FILE"]=$paths.mysql_app_password
    $values["AYDRA_${mode}_MYSQL_ROOT_SECRET_FILE"]=$paths.mysql_root_password
    $values["AYDRA_${mode}_MYSQL_PROVISIONING_SECRET_FILE"]=$paths.mysql_provisioning_password
    $values["AYDRA_${mode}_REDIS_SECRET_FILE"]=$paths.redis_password
    if ($Profile.Mode -eq 'dev' -and $Profile.SmtpEnabled) {
        $values['AYDRA_GMAIL_SECRET_FILE'] = $paths.gmail_password
        $values['AYDRA_SMTP_USERNAME'] = 'automatiquexmail@gmail.com'
        $values['AYDRA_SMTP_FROM_ADDRESS'] = 'automatiquexmail@gmail.com'
        $values['AYDRA_SMTP_FROM_NAME'] = 'Aydra'
    }
    if ($Profile.Mode -eq 'stable') {

        $values['AYDRA_STABLE_HTTP_PORT']=$Profile.Port
        $values['AYDRA_STABLE_APP_URL']=$Profile.Url

        $generation = 'default'

        if ($null -ne $Profile.PSObject.Properties['VolumeGeneration']) {
            $generation = $Profile.VolumeGeneration
        }

        $names = Get-AydraVolumeNames `
            -Mode stable `
            -Generation $generation

        $values['AYDRA_STABLE_MYSQL_VOLUME']=$names.Mysql
        $values['AYDRA_STABLE_REDIS_VOLUME']=$names.Redis
        $values['AYDRA_STABLE_STORAGE_VOLUME']=$names.Storage
    }
    $lines = foreach ($entry in $values.GetEnumerator()) {
        $value = ([string]$entry.Value).Replace('\','/')
        if ($value -match "['\r\n\x00]") { throw 'Unsupported profile path.' }
        "$($entry.Key)='$value'"
    }
    $text=($lines -join "`n")+"`n"
    if(Test-Path -LiteralPath $Profile.InterpolationFile){
        $null=Get-AydraPrivateFile $Profile.InterpolationFile
        if([IO.File]::ReadAllText($Profile.InterpolationFile) -ceq $text){return}
    }
    Write-AydraText $Profile.InterpolationFile $text
}
function New-AydraProfile([string]$Mode,[string]$Root,[string]$Repo,[int]$Port) {
    $directory = Join-Path $Root $Mode
    if (Test-Path -LiteralPath $directory) { throw 'Partial/existing profile: inspect it; never regenerate its secrets.' }
    $manifest = if ($Mode -eq 'stable') { Get-AydraRelease } else { $null }
    Set-AydraPrivateDirectory $directory
    $url = if ($Mode -eq 'dev') { 'http://aydra-dev.localhost:8080' } elseif ($Port -eq 80) { 'http://aydra.localhost' } else { "http://aydra.localhost:$Port" }
    $text = @(
        'APP_NAME=Aydra','APP_ENV=local',('APP_KEY=base64:'+(New-AydraRandom -Base64)),'APP_DEBUG=false',"APP_URL=$url",
        'APP_LOCALE=fr','APP_FALLBACK_LOCALE=en','LOG_CHANNEL=single','LOG_LEVEL=warning','FILESYSTEM_DISK=local',
        "CACHE_PREFIX=aydra:${Mode}:cache:",'MAIL_MAILER=array','MAIL_FROM_ADDRESS=aydra@example.test','MAIL_FROM_NAME=Aydra',
        'REDIS_CLIENT=phpredis','REDIS_DB=0','REDIS_CACHE_DB=1','REDIS_SESSIONS_DB=2','REDIS_QUEUES_DB=3','REDIS_LOCKS_DB=4','REDIS_PERMISSIONS_DB=5','REDIS_RATE_LIMITER_DB=6','REDIS_CATALOGS_DB=7','REDIS_HORIZON_DB=8'
    ) -join "`n"
    Write-AydraText (Join-Path $directory 'application.env') ($text+"`n") -New
    $paths=Get-AydraSecretPaths $directory
    foreach ($key in $paths.Keys) { Write-AydraText $paths[$key] (New-AydraRandom) -New }
    $meta = [ordered]@{
        mode=$Mode
        port=$Port
        sha=$null
        volume_generation='default'
    }
    if ($manifest) { $null=Save-AydraRelease $manifest $directory; $meta.sha=$manifest.sha }
    Write-AydraText (Join-Path $directory 'profile.json') ($meta | ConvertTo-Json) -New
    $profile=Get-AydraProfile $Mode $Root $Repo
    Write-AydraInterpolation $profile
    return $profile
}
function Assert-AydraManagedEnv($Profile) {
    $file = (Get-AydraPrivateFile $Profile.ExpectedEnvFile).Path
    $expected = @{APP_ENV='local';APP_DEBUG='false';APP_URL=$Profile.Url;FILESYSTEM_DISK='local';MAIL_MAILER='array';CACHE_PREFIX="aydra:$($Profile.Mode):cache:";REDIS_CLIENT='phpredis';REDIS_DB='0';REDIS_CACHE_DB='1';REDIS_SESSIONS_DB='2';REDIS_QUEUES_DB='3';REDIS_LOCKS_DB='4';REDIS_PERMISSIONS_DB='5';REDIS_RATE_LIMITER_DB='6';REDIS_CATALOGS_DB='7';REDIS_HORIZON_DB='8'}
    $optional = @('APP_NAME','APP_KEY','APP_LOCALE','APP_FALLBACK_LOCALE','LOG_CHANNEL','LOG_LEVEL','MAIL_FROM_ADDRESS','MAIL_FROM_NAME')
    $seen=@{}
    foreach ($line in [IO.File]::ReadAllLines($file)) {
        if ($line -eq '') { continue }
        if ($line -cnotmatch '^([A-Z0-9_]+)=(.*)$') { throw 'Unexpected managed env format.' }
        $key=$Matches[1];$value=$Matches[2]
        if ($seen.ContainsKey($key) -or (-not $expected.ContainsKey($key) -and $key -notin $optional -and $key -notmatch '^BILLING_[A-Z0-9_]+$')) { throw 'Unexpected/duplicate managed env setting.' }
        if ($expected.ContainsKey($key) -and $value -cne $expected[$key]) { throw 'Managed env setting mismatch.' }
        $seen[$key]=$true
    }
    foreach ($key in $expected.Keys) { if (-not $seen.ContainsKey($key)) { throw 'Missing managed env setting.' } }
}
