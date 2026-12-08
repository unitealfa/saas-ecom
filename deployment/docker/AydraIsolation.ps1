#Requires -Version 5.1

function Get-AydraComposeConfiguration {
    param([Parameter(Mandatory=$true)]$Profile)
    try {
        $json = Invoke-AydraCompose -Profile $Profile -Arguments @('config','--format','json','--no-env-resolution') -Timeout 30
        $result = $json | ConvertFrom-Json -ErrorAction Stop
        if ($null -eq $result.services) { throw 'Invalid model.' }
        return $result
    } catch { throw 'Cannot resolve the authorized Compose model.' }
}

function Test-AydraComposeStructure {
    [CmdletBinding()]
    param(
        [Parameter(Mandatory = $true)][ValidateSet('dev', 'stable')][string] $Mode,
        [Parameter(Mandatory = $true)][string] $Project,
        [Parameter(Mandatory = $true)][object] $Configuration,
        [Parameter(Mandatory = $true)][string] $ExpectedEnvFile,
        [Parameter(Mandatory = $true)][hashtable] $ExpectedSecrets,
        [string] $VolumeGeneration = 'default'
    )

    $expectedProject = 'aydra-' + $Mode
    if ($Project -cne $expectedProject -or $Configuration.name -cne $expectedProject) {
        throw 'Le projet Compose ne correspond pas au mode demandé.'
    }
    if ($env:COMPOSE_PROJECT_NAME -and $env:COMPOSE_PROJECT_NAME -cne $expectedProject) {
        throw 'La variable COMPOSE_PROJECT_NAME est incompatible.'
    }
    $expectedServices = @('nginx', 'php-fpm', 'mysql', 'redis', 'horizon', 'provisioning', 'scheduler')
    if ($Mode -eq 'dev') { $expectedServices += 'vite' }
    $actualServices = @($Configuration.services.PSObject.Properties.Name)
    if ($actualServices.Count -ne $expectedServices.Count -or @($expectedServices | Where-Object { $_ -notin $actualServices }).Count -ne 0 -or
        $Configuration.networks.backend.internal -ne $true) {
        throw 'Les services ou le reseau backend sont incompatibles.'
    }
    foreach ($name in @('mysql', 'redis', 'php-fpm', 'horizon', 'provisioning', 'scheduler')) {
        if (@($Configuration.services.$name.ports | Where-Object { $null -ne $_ }).Count -gt 0) {
            throw 'Un service interne publie un port.'
        }
    }

    $names = Get-AydraVolumeNames `
        -Mode $Mode `
        -Generation $VolumeGeneration

    $expectedNames = @{
        'mysql-data' = $names.Mysql
        'redis-data' = $names.Redis
        'storage' = $names.Storage
    }

    foreach ($volume in $expectedNames.Keys) {
        if ($Configuration.volumes.$volume.name -cne $expectedNames[$volume]) {
            throw 'Volume does not match the authorized profile generation.'
        }
    }

    $ports = @($Configuration.services.nginx.ports)
    if ($ports.Count -ne 1 -or $ports[0].host_ip -ne '127.0.0.1' -or [int] $ports[0].target -ne 80 -or $ports[0].protocol -ne 'tcp') {
        throw 'La publication HTTP est incompatible.'
    }
    $port = [int] $ports[0].published
    $app = $Configuration.services.'php-fpm'.environment
    $uri = $null
    if (-not [Uri]::TryCreate([string] $app.APP_URL, [UriKind]::Absolute, [ref] $uri) -or
        $uri.Scheme -ne 'http' -or $uri.Port -ne $port -or
        ($Mode -eq 'dev' -and ($uri.Host -cne 'aydra-dev.localhost' -or $port -ne 8080)) -or
        ($Mode -eq 'stable' -and $uri.Host -cne 'aydra.localhost')) {
        throw 'URL applicative et le port publié sont incompatibles.'
    }
    $smtpEnabled = $Mode -eq 'dev' -and $ExpectedSecrets.ContainsKey('gmail_password')
    if ($smtpEnabled -and $app.MAIL_MAILER -cne 'smtp') {
        throw 'Le transport de messagerie du développement est incompatible.'
    }
    foreach ($name in @('php-fpm', 'horizon', 'provisioning', 'scheduler')) {
        $values = $Configuration.services.$name.environment
        $expectedUser = if ($name -eq 'provisioning') { "aydra_${Mode}_provisioning" } else { "aydra_${Mode}_app" }
        if ($values.DB_USERNAME -cne $expectedUser -or $values.REDIS_PREFIX -cne "aydra:${Mode}:" -or
            $values.REDIS_PERMISSIONS_PREFIX -cne "aydra:${Mode}:permissions:" -or
            $values.HORIZON_PREFIX -cne "aydra:${Mode}:horizon:" -or
            $values.APP_URL -cne $app.APP_URL -or
            $values.AYDRA_REFERENCE_CACHE_DEPLOYMENT -cne $expectedProject -or
            $values.AYDRA_REFERENCE_CACHE_VALIDATED -ne 'false' -or
            $values.AYDRA_REFERENCE_CACHE_DIRECT_READS -ne 'true') {
            throw 'La configuration applicative ne correspond pas au mode demandé.'
        }
    }

    $expectedVolumes = @('mysql-data','redis-data','storage')
    if ($Mode -eq 'dev') { $expectedVolumes += 'vite-state' }
    $actualVolumes = @($Configuration.volumes.PSObject.Properties.Name)
    if ($actualVolumes.Count -ne $expectedVolumes.Count -or @($expectedVolumes | Where-Object { $_ -notin $actualVolumes }).Count) { throw 'Unexpected volume.' }
    foreach ($volumeName in $actualVolumes) {
        $definition = $Configuration.volumes.$volumeName
        if ($definition.external -eq $true -or $definition.driver_opts -or ($definition.driver -and $definition.driver -ne 'local')) { throw 'Unexpected volume driver.' }
    }
    if ($Mode -eq 'dev') {
        $vite = $Configuration.services.vite
        $vp = @($vite.ports)
        $vm = @($vite.volumes)
        if ($Configuration.volumes.'vite-state'.name -cne 'aydra-dev-vite-state' -or
            $vp.Count -ne 1 -or $vp[0].host_ip -cne '127.0.0.1' -or [int]$vp[0].published -ne 5173 -or [int]$vp[0].target -ne 5173 -or
            $vm.Count -ne 1 -or $vm[0].type -ne 'volume' -or $vm[0].source -cne 'vite-state' -or $vm[0].target -cne '/app/vite-state' -or
            $vite.user -cne '82:82' -or 'ALL' -notin @($vite.cap_drop) -or $vite.env_file -or $vite.secrets) { throw 'Invalid Vite isolation.' }
    } else {
        foreach ($name in $expectedServices) {
            if ($Configuration.services.$name.build -or $Configuration.services.$name.develop) { throw 'Stable cannot build or watch.' }
        }
        foreach ($name in @('php-fpm','nginx','horizon','provisioning','scheduler')) {
            if ($Configuration.services.$name.image -cnotmatch '^ghcr\.io/unitealfa/aydra-(web|worker|nginx)@sha256:[0-9a-f]{64}$') { throw 'Stable image is not pinned.' }
        }
    }
    $networks = @($Configuration.networks.PSObject.Properties.Name)
    $expectedNetworksAll = @('backend','frontend')
    if ($smtpEnabled) { $expectedNetworksAll += 'smtp-egress' }
    if ($networks.Count -ne $expectedNetworksAll.Count -or @($expectedNetworksAll | Where-Object { $_ -notin $networks }).Count -gt 0) {
        throw 'Les reseaux Compose sont incompatibles.'
    }
    foreach ($network in $networks) {
        $definition = $Configuration.networks.$network
        if ($definition.external -eq $true -or $definition.name -cne "$expectedProject`_$network" -or ($network -eq 'smtp-egress' -and $definition.internal -eq $true)) {
            throw 'Un reseau est externe ou partage.'
        }
    }
    foreach ($name in $expectedServices) {
        $service = $Configuration.services.$name
        $expectedNetworks = @(if ($name -eq 'nginx') { 'frontend'; 'backend' } elseif ($name -eq 'vite') { 'frontend' } else { 'backend' })
        if ($smtpEnabled -and $name -in @('php-fpm','horizon')) { $expectedNetworks += 'smtp-egress' }
        $attached = @($service.networks.PSObject.Properties.Name)
        if ($attached.Count -ne $expectedNetworks.Count -or @($expectedNetworks | Where-Object { $_ -notin $attached }).Count -gt 0 -or
            ('no-new-privileges:true' -notin @($service.security_opt) -and 'no-new-privileges' -notin @($service.security_opt)) -or $service.privileged -eq $true -or $service.network_mode -or $service.pid -or $service.cap_add) {
            throw 'Les protections reseau ou privileges sont incompatibles.'
        }
    }
    $secretNames = @('mysql_app_password', 'mysql_root_password', 'mysql_provisioning_password', 'redis_password')
    if ($smtpEnabled) { $secretNames += 'gmail_password' }
    if (@($Configuration.secrets.PSObject.Properties.Name).Count -ne $secretNames.Count -or $ExpectedSecrets.Count -ne $secretNames.Count) {
        throw 'Les secrets Compose sont incompatibles.'
    }
    foreach ($secret in $secretNames) {
        if (-not $ExpectedSecrets.ContainsKey($secret) -or [string]::IsNullOrWhiteSpace([string]$ExpectedSecrets[$secret]) -or
            [string]::IsNullOrWhiteSpace([string]$Configuration.secrets.$secret.file) -or
            [IO.Path]::GetFullPath([string]$Configuration.secrets.$secret.file) -ine [IO.Path]::GetFullPath([string]$ExpectedSecrets[$secret])) {
            throw 'Un chemin de secret Compose est incompatible.'
        }
    }
    foreach ($name in $expectedServices) {
        $expected = @(switch ($name) {
            'nginx' { @() }
            'vite' { @() }
            'mysql' { @('mysql_root_password') }
            'redis' { @('redis_password') }
            'provisioning' { @('mysql_provisioning_password', 'redis_password') }
            default { @('mysql_app_password', 'redis_password') }
        })
        if ($smtpEnabled -and $name -in @('php-fpm','horizon')) { $expected += 'gmail_password' }
        $mounted = @($Configuration.services.$name.secrets | Where-Object { $null -ne $_ } | ForEach-Object { if ($_ -is [string]) { $_ } else { $_.source } })
        if ($mounted.Count -ne $expected.Count -or @($expected | Where-Object { $_ -notin $mounted }).Count -gt 0) {
            throw 'Les secrets montes sont incompatibles.'
        }
    }
    foreach ($name in @('php-fpm', 'horizon', 'provisioning', 'scheduler')) {
        $service = $Configuration.services.$name
        $envFiles = @($service.env_file)
        if ($envFiles.Count -ne 1 -or $envFiles[0].format -cne 'raw' -or
            [string]::IsNullOrWhiteSpace([string]$envFiles[0].path) -or
            [IO.Path]::GetFullPath([string]$envFiles[0].path) -ine [IO.Path]::GetFullPath($ExpectedEnvFile)) {
            throw 'Le fichier de configuration applicative est incompatible.'
        }
        $values = $service.environment
        $domain = if ($Mode -eq 'dev') { 'aydra-dev.localhost' } else { 'aydra.localhost' }
        $dbSecret = if ($name -eq 'provisioning') { '/run/secrets/mysql_provisioning_password' } else { '/run/secrets/mysql_app_password' }
        if ($values.AYDRA_ISOLATION_MODE -cne $Mode -or $values.SAAS_BASE_DOMAIN -cne $domain -or
            $values.SESSION_COOKIE -cne "aydra_${Mode}_session" -or $values.SESSION_DRIVER -cne 'database' -or $values.SESSION_DOMAIN -or
            $values.DB_CONNECTION -cne 'mysql' -or $values.DB_HOST -cne 'mysql' -or [string]$values.DB_PORT -cne '3306' -or
            $values.DB_DATABASE -cne 'aydra' -or $values.DB_URL -or $values.DB_SOCKET -or
            $values.AYDRA_DB_SECRET_FILE -cne $dbSecret -or $values.REDIS_HOST -cne 'redis' -or
            [string]$values.REDIS_PORT -cne '6379' -or $values.REDIS_URL -or
            $values.QUEUE_CONNECTION -cne 'redis' -or $values.QUEUE_ACCOUNT_MAIL_CONNECTION -cne 'redis' -or
            $values.CACHE_STORE -cne 'redis' -or $values.CACHE_LIMITER_STORE -cne 'redis-limiter' -or
            $values.CACHE_SCHEDULER_STORE -cne 'redis-locks' -or $values.PERMISSION_CACHE_STORE -cne 'redis-permissions' -or
            $values.AYDRA_LOCAL_WORKERS -cne 'off' -or
            ($name -eq 'provisioning' -and $values.AYDRA_FINAL_APP_DB_USER -cne "aydra_${Mode}_app") -or
            $values.MAIL_URL) {
            throw 'Les parametres applicatifs sont incompatibles.'
        }
        if ($smtpEnabled -and $name -in @('php-fpm','horizon')) {
            if ($values.MAIL_MAILER -cne 'smtp' -or [string]$values.AYDRA_GMAIL_SMTP -cne '1' -or
                $values.MAIL_SCHEME -cne 'smtp' -or $values.MAIL_HOST -cne 'smtp.gmail.com' -or [string]$values.MAIL_PORT -cne '587' -or
                $values.MAIL_USERNAME -cne 'automatiquexmail@gmail.com' -or $values.MAIL_FROM_ADDRESS -cne 'automatiquexmail@gmail.com' -or
                $values.MAIL_FROM_NAME -cne 'Aydra' -or [string]$values.MAIL_SMTP_TIMEOUT -cne '20' -or
                [string]$values.MAIL_REQUIRE_TLS -cne 'true' -or [string]$values.MAIL_VERIFY_PEER -cne 'true') { throw 'Configuration Gmail DEV incompatible.' }
        } elseif ($values.MAIL_MAILER -cne 'array' -or $values.AYDRA_GMAIL_SMTP) {
            throw 'Transport de messagerie incompatible.'
        }
        if ($name -ne 'php-fpm' -and ($service.user -cne '82:82' -or 'ALL' -notin @($service.cap_drop))) {
            throw 'Les privileges du worker sont incompatibles.'
        }
        $mounts = @($service.volumes)
        $expectedMounts = if ($Mode -eq 'dev' -and $name -eq 'php-fpm') { 2 } else { 1 }
        $storage = @($mounts | Where-Object { $_.target -ceq '/app/storage' })
        if ($mounts.Count -ne $expectedMounts -or $storage.Count -ne 1 -or $storage[0].type -cne 'volume' -or $storage[0].source -cne 'storage' -or $storage[0].read_only -eq $true) {
            throw 'Le stockage applicatif est incompatible.'
        }
        if ($expectedMounts -eq 2) {
            $hot = @($mounts | Where-Object { $_.target -ceq '/app/vite-state' })
            if ($hot.Count -ne 1 -or $hot[0].type -cne 'volume' -or $hot[0].source -cne 'vite-state' -or $hot[0].read_only -ne $true) { throw 'Invalid shared Vite state.' }
        }
    }
    $public = @($Configuration.services.nginx.volumes)
    if ($public.Count -ne 1 -or $public[0].type -cne 'volume' -or $public[0].source -cne 'storage' -or
        $public[0].target -cne '/app/storage/app/public' -or $public[0].read_only -ne $true -or
        $public[0].volume.subpath -cne 'app/public' -or $public[0].volume.nocopy -ne $true) {
        throw 'Le stockage public Nginx est incompatible.'
    }
    foreach ($pair in @(@('mysql', 'mysql-data', '/var/lib/mysql'), @('redis', 'redis-data', '/data'))) {
        $mounts = @($Configuration.services.($pair[0]).volumes)
        if ($mounts.Count -ne 1 -or $mounts[0].type -cne 'volume' -or $mounts[0].source -cne $pair[1] -or $mounts[0].target -cne $pair[2]) {
            throw 'Le stockage des donnees est incompatible.'
        }
    }
}

function Get-AydraPrivateFile {
    [CmdletBinding()]
    param([Parameter(Mandatory = $true)][string] $Path)

    try {
        $fullPath = [IO.Path]::GetFullPath($Path)
        $repository = [IO.Path]::GetFullPath((Join-Path $PSScriptRoot '../..')).TrimEnd('\') + '\'
        if ($fullPath.StartsWith($repository, [StringComparison]::OrdinalIgnoreCase) -or
            $fullPath.StartsWith('\\') -or $fullPath.Substring(2).Contains(':')) { throw 'Unsafe path' }
        $item = Get-Item -LiteralPath $fullPath -Force -ErrorAction Stop
        if ($item.PSIsContainer) { throw 'Not a file' }
        $current = $item
        while ($null -ne $current) {
            if (($current.Attributes -band [IO.FileAttributes]::ReparsePoint) -ne 0) { throw 'Reparse point' }
            $current = if ($current -is [IO.FileInfo]) { $current.Directory } else { $current.Parent }
        }
        if (-not ('AydraFileIdentity' -as [type])) {
            Add-Type -TypeDefinition @'
using System;
using System.Runtime.InteropServices;
using System.Text;
using Microsoft.Win32.SafeHandles;
public static class AydraFileIdentity {
    [StructLayout(LayoutKind.Sequential)] public struct Info {
        public uint Attributes, CreationLow, CreationHigh, AccessLow, AccessHigh, WriteLow, WriteHigh;
        public uint Volume, SizeHigh, SizeLow, Links, IndexHigh, IndexLow;
    }
    [DllImport("kernel32.dll", SetLastError = true)]
    public static extern bool GetFileInformationByHandle(SafeFileHandle handle, out Info info);
    [DllImport("kernel32.dll", CharSet = CharSet.Unicode, SetLastError = true)]
    public static extern uint GetFinalPathNameByHandle(SafeFileHandle handle, StringBuilder path, uint length, uint flags);
}
'@ -ErrorAction Stop
        }
        $stream = [IO.File]::Open($fullPath, [IO.FileMode]::Open, [IO.FileAccess]::Read, [IO.FileShare]::Read)
        try {
            $info = New-Object AydraFileIdentity+Info
            if (-not [AydraFileIdentity]::GetFileInformationByHandle($stream.SafeFileHandle, [ref]$info) -or $info.Links -ne 1) {
                throw 'Unverifiable file identity'
            }
            $buffer = New-Object Text.StringBuilder 32768
            $length = [AydraFileIdentity]::GetFinalPathNameByHandle($stream.SafeFileHandle, $buffer, [uint32]$buffer.Capacity, 0)
            if ($length -eq 0 -or $length -ge $buffer.Capacity) { throw 'Unverifiable final path' }
            $resolved = $buffer.ToString()
            if (-not $resolved.StartsWith('\\?\') -or $resolved.StartsWith('\\?\UNC\', [StringComparison]::OrdinalIgnoreCase)) { throw 'Unsupported path' }
            $resolved = $resolved.Substring(4)
            if ($resolved.StartsWith($repository, [StringComparison]::OrdinalIgnoreCase)) { throw 'Repository file' }
            $identity = '{0:X8}:{1:X8}{2:X8}' -f $info.Volume, $info.IndexHigh, $info.IndexLow
        } finally { $stream.Dispose() }
        $acl = Get-Acl -LiteralPath $fullPath -ErrorAction Stop
        $allowed = @(
            [Security.Principal.WindowsIdentity]::GetCurrent().User.Value,
            'S-1-5-18', 'S-1-5-32-544'
        )
        $owner = (New-Object Security.Principal.NTAccount($acl.Owner)).Translate([Security.Principal.SecurityIdentifier]).Value
        if ($owner -notin $allowed) { throw 'Unexpected owner' }
        foreach ($rule in $acl.Access) {
            if ($rule.AccessControlType -eq [Security.AccessControl.AccessControlType]::Allow) {
                $sid = $rule.IdentityReference.Translate([Security.Principal.SecurityIdentifier]).Value
                if ($sid -notin $allowed) { throw 'Unexpected access' }
            }
        }
        return [pscustomobject]@{ Path = $resolved; Identity = $identity }
    } catch {
        throw 'Fichier de configuration ou secret absent, accessible ou non protege.'
    }
}

function Test-AydraPrivateIsolation {
    [CmdletBinding()]
    param(
        [Parameter(Mandatory = $true)][object[]] $Environments
    )
    if ($Environments.Count -lt 1 -or $Environments.Count -gt 3) { throw 'Liste des environnements invalide.' }
    $paths = @{}
    $modes = @{}
    $keysSeen = New-Object 'System.Collections.Generic.HashSet[string]' ([StringComparer]::Ordinal)
    $passwordsSeen = New-Object 'System.Collections.Generic.HashSet[string]' ([StringComparer]::Ordinal)
    foreach ($environment in $Environments) {
        if ($environment.Mode -cnotin @('dev', 'stable', 'historical') -or $modes.ContainsKey([string]$environment.Mode)) {
            throw 'Mode absent, inconnu ou duplique.'
        }
        $modes[[string]$environment.Mode] = $true
        $configFile = Get-AydraPrivateFile -Path $environment.ConfigPath
        if ($paths.ContainsKey($configFile.Identity)) { throw 'Un fichier de configuration ou secret est partage.' }
        $paths[$configFile.Identity] = $true
        try {
            $lines = [IO.File]::ReadAllLines($configFile.Path)
            $keys = @($lines | Where-Object { $_ -cmatch '^APP_KEY=' })
            if ($keys.Count -ne 1 -or $keys[0] -cnotmatch '^APP_KEY=base64:([A-Za-z0-9+/]+={0,2})$') { throw 'Invalid key' }
            $key = $Matches[1]
            $decoded = [Convert]::FromBase64String($key)
            if ($decoded.Length -ne 32 -or -not $keysSeen.Add([Convert]::ToBase64String($decoded))) { throw 'Invalid key' }
            $required = @('mysql_app_password', 'mysql_root_password', 'mysql_provisioning_password', 'redis_password')
            if ($environment.Mode -eq 'dev' -and $environment.SecretPaths.ContainsKey('gmail_password')) { $required += 'gmail_password' }
            if ($environment.SecretPaths -isnot [hashtable] -or $environment.SecretPaths.Count -ne $required.Count) { throw 'Missing secret' }
            foreach ($secret in $required) {
                if (-not $environment.SecretPaths.ContainsKey($secret)) { throw 'Missing secret' }
                $secretFile = Get-AydraPrivateFile -Path $environment.SecretPaths[$secret]
                if ($paths.ContainsKey($secretFile.Identity)) { throw 'Shared path' }
                $paths[$secretFile.Identity] = $true
                $value = [IO.File]::ReadAllText($secretFile.Path).TrimEnd("`r", "`n")
                if ([string]::IsNullOrWhiteSpace($value) -or -not $passwordsSeen.Add($value) -or
                    ($secret -eq 'redis_password' -and $value -cnotmatch '^[0-9a-f]{64}$')) { throw 'Invalid secret' }
            }
        } catch {
            throw 'Isolation des configurations et secrets impossible ou invalide.'
        }
    }
}

function Assert-AydraIsolation {
    param([Parameter(Mandatory=$true)][object[]]$Environments,[Parameter(Mandatory=$true)]$Inventory,[string]$HistoricalDirectory)
    $profiles = @(); $modes = @{}; $ports = @{}
    foreach ($environment in $Environments) {
        $mode = [string]$environment.Mode
        if ($mode -cnotin @('dev','stable') -or $modes.ContainsKey($mode)) { throw 'Invalid inventory.' }
        $modes[$mode] = $true
        Assert-AydraVolumeOwners $Inventory "aydra-$mode"
        $configuration = Get-AydraComposeConfiguration $environment
        $generation = 'default'

        if ($environment.VolumeGeneration) {
            $generation = $environment.VolumeGeneration
        }

        Test-AydraComposeStructure -Mode $mode -Project "aydra-$mode" -Configuration $configuration -ExpectedEnvFile $environment.ExpectedEnvFile -ExpectedSecrets $environment.ExpectedSecrets -VolumeGeneration $generation
        $port = [int]$configuration.services.nginx.ports[0].published
        if ($port -ne $environment.Port -or $ports.ContainsKey($port) -or ($mode -eq 'stable' -and $port -eq 5173)) { throw 'HTTP port conflict.' }
        $ports[$port] = $true
        if ($mode -eq 'stable') {
            foreach ($pair in @(@('nginx','nginx'),@('php-fpm','web'),@('horizon','worker'),@('provisioning','worker'),@('scheduler','worker'))) {
                if ($configuration.services.($pair[0]).image -cne $environment.Images.($pair[1])) { throw 'Stable manifest mismatch.' }
            }
        }
        $profiles += [pscustomobject]@{Mode=$mode; ConfigPath=$environment.ExpectedEnvFile; SecretPaths=$environment.ExpectedSecrets}
    }
    foreach ($mode in @('dev','stable')) {
        if ((Test-AydraProjectExists $Inventory "aydra-$mode") -and -not $modes.ContainsKey($mode)) { throw 'An unmanaged Aydra project exists.' }
    }
    if (Test-AydraProjectExists $Inventory 'aydra-final') {
        if (-not $HistoricalDirectory) { throw 'Historical resources exist. Supply -HistoricalDirectory with the actual historical secret directory.' }
        $paths = @{
            mysql_app_password=(Join-Path $HistoricalDirectory 'mysql-app.password')
            mysql_root_password=(Join-Path $HistoricalDirectory 'mysql-root.password')
            mysql_provisioning_password=(Join-Path $HistoricalDirectory 'mysql-provisioning.password')
            redis_password=(Join-Path $HistoricalDirectory 'redis.password')
        }
        $historicalContainers = @(
            $Inventory.Containers | Where-Object {
                $_ -like 'aydra-final-*' -or
                $_ -like '*|aydra-final'
            }
        )

        if ($historicalContainers.Count -gt 0) {

            # Existing historical containers must still be attested.
            Assert-AydraHistoricalFiles $Inventory $HistoricalDirectory $paths

        } else {

            # A retired historical environment may retain detached volumes.
            # These volumes must never be attached to DEV or STABLE.

            $expectedArchives = @(
                'aydra-final-mysql-data',
                'aydra-final-redis-data',
                'aydra-final-laravel-storage'
            )

            $actualArchives = @(
                $Inventory.Volumes | Where-Object {
                    $_ -like 'aydra-final-*'
                }
            )

            if ($actualArchives.Count -ne $expectedArchives.Count) {
                throw 'Historical archive inventory incomplete or unexpected.'
            }

            foreach ($volume in $expectedArchives) {

                if ($volume -notin $actualArchives) {
                    throw 'Expected historical archive volume missing.'
                }

                $owner = (
                    Invoke-AydraDocker @(
                        'volume',
                        'inspect',
                        $volume,
                        '--format',
                        '{{index .Labels "com.docker.compose.project"}}'
                    )
                ).Trim()

                if ($owner -cne 'aydra-final') {
                    throw 'Historical archive ownership mismatch.'
                }

                $consumers = (
                    Invoke-AydraDocker @(
                        'ps',
                        '-aq',
                        '--filter',
                        "volume=$volume"
                    )
                )

                if ($consumers -and $consumers.Trim()) {
                    throw 'Historical archive is attached to a container.'
                }
            }

            Write-Host 'Historical archive: detached volumes retained.' -ForegroundColor Cyan
        }
        $profiles += [pscustomobject]@{Mode='historical'; ConfigPath=(Join-Path $HistoricalDirectory 'application.env'); SecretPaths=$paths}
        # Historical port 80 is reserved while historical resources exist; no automatic cutover.
        if ($ports.ContainsKey(80)) { throw 'Port 80 reserved for historical Aydra. Use a temporary stable port.' }
    }
    Test-AydraPrivateIsolation -Environments $profiles
}
