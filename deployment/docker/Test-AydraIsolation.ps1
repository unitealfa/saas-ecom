#Requires -Version 5.1
# Only fictitious profiles; Docker config is read-only. No build, up, stop, or data access.
$ErrorActionPreference='Stop'
$script:AydraRepo=(Resolve-Path (Join-Path $PSScriptRoot '../..')).Path
. (Join-Path $PSScriptRoot 'AydraIsolation.ps1')
. (Join-Path $PSScriptRoot 'AydraRuntime.ps1')
. (Join-Path $PSScriptRoot 'AydraProfiles.ps1')
$root=Join-Path ([Environment]::GetFolderPath('LocalApplicationData')) ('AydraFixture-'+[guid]::NewGuid().ToString('N'))
Set-AydraPrivateDirectory $root
$passed=0;$failed=0
function Invoke-Case([string]$Name,[scriptblock]$Action,[switch]$Reject) {
    $threw=$false;$reason=''
    try { $null=& $Action } catch { $threw=$true;$reason=$_.Exception.Message }
    if($threw -eq [bool]$Reject){$script:passed++;Write-Host "PASS $Name" -ForegroundColor Green}
    else{$script:failed++;Write-Host "FAIL $Name : $reason" -ForegroundColor Red}
}
function Copy-Model($Model){$Model|ConvertTo-Json -Depth 80|ConvertFrom-Json}
function Verify-Model($Model,$Profile){Test-AydraComposeStructure -Mode $Profile.Mode -Project "aydra-$($Profile.Mode)" -Configuration $Model -ExpectedEnvFile $Profile.ExpectedEnvFile -ExpectedSecrets $Profile.ExpectedSecrets}
function Private-Profile($Profile){[pscustomobject]@{Mode=$Profile.Mode;ConfigPath=$Profile.ExpectedEnvFile;SecretPaths=$Profile.ExpectedSecrets}}
try {
    Assert-AydraEngine
    $dev=New-AydraProfile dev $root $script:AydraRepo 8080
    Write-AydraText $dev.ExpectedSecrets.gmail_password 'smtp-test-password' -New
    $stableDir=Join-Path $root 'stable';Set-AydraPrivateDirectory $stableDir
    $sha='a'*40
    $fake=[pscustomobject]@{schema=1;sha=$sha;database_fingerprint=('b'*64);images=[pscustomobject]@{web=('ghcr.io/unitealfa/aydra-web@sha256:'+('1'*64));worker=('ghcr.io/unitealfa/aydra-worker@sha256:'+('2'*64));nginx=('ghcr.io/unitealfa/aydra-nginx@sha256:'+('3'*64))};compose=[pscustomobject]@{}}
    $release=Join-Path $stableDir ('release-'+$sha);Set-AydraPrivateDirectory $release
    foreach($file in @('compose.final.yml','compose.stable-isolation.yml','compose.stable.yml')){
        Copy-Item -LiteralPath (Join-Path $PSScriptRoot $file) -Destination $release
        $fake.compose|Add-Member -NotePropertyName $file -NotePropertyValue (Get-FileHash -LiteralPath (Join-Path $release $file) -Algorithm SHA256).Hash.ToLowerInvariant()
    }
    Write-AydraText (Join-Path $release 'manifest.json') ($fake|ConvertTo-Json -Depth 8) -New
    Write-AydraText (Join-Path $stableDir 'profile.json') (@{mode='stable';port=18083;sha=$sha}|ConvertTo-Json) -New
    $stableEnv=[IO.File]::ReadAllText($dev.ExpectedEnvFile).Replace($dev.Url,'http://aydra.localhost:18083').Replace('aydra:dev:cache:','aydra:stable:cache:')
    $stableEnv=[regex]::Replace($stableEnv,'(?m)^APP_KEY=base64:.*$',('APP_KEY=base64:'+(New-AydraRandom -Base64)))
    Write-AydraText (Join-Path $stableDir 'application.env') $stableEnv -New
    $secrets=Get-AydraSecretPaths $stableDir
    foreach($file in $secrets.Values){Write-AydraText $file (New-AydraRandom) -New}
    $stable=Get-AydraProfile stable $root $script:AydraRepo
    Write-AydraInterpolation $stable
    $devModel=Get-AydraComposeConfiguration $dev;$stableModel=Get-AydraComposeConfiguration $stable
    $dp=Private-Profile $dev;$sp=Private-Profile $stable
    $empty=[pscustomobject]@{Volumes=@();Containers=@();Networks=@()}
    Invoke-Case 'DEV effective Compose' { Verify-Model $devModel $dev;Assert-AydraManagedEnv $dev }
    Invoke-Case 'DEV without SMTP' {
        $modeFile=Join-Path $dev.Directory 'mail-mode.txt'
        Write-AydraText $modeFile 'array' -New
        try {
            $withoutMail=Get-AydraProfile dev $root $script:AydraRepo
            Write-AydraInterpolation $withoutMail
            Verify-Model (Get-AydraComposeConfiguration $withoutMail) $withoutMail
            Test-AydraPrivateIsolation @((Private-Profile $withoutMail))
        } finally {
            Write-AydraText $modeFile 'gmail'
            Write-AydraInterpolation $dev
        }
    }
    Invoke-Case 'Invalid mail mode is rejected' {
        $modeFile=Join-Path $dev.Directory 'mail-mode.txt'
        Write-AydraText $modeFile 'invalide'
        try { $null=Get-AydraProfile dev $root $script:AydraRepo }
        finally { Write-AydraText $modeFile 'gmail' }
    } -Reject
    Invoke-Case 'STABLE effective Compose' { Verify-Model $stableModel $stable;Assert-AydraManagedEnv $stable }
    Invoke-Case 'DEV only (no historical resources)' { Assert-AydraIsolation -Environments @($dev) -Inventory $empty }
    Invoke-Case 'STABLE only (no historical resources)' { Assert-AydraIsolation -Environments @($stable) -Inventory $empty }
    Invoke-Case 'DEV + STABLE' { Assert-AydraIsolation -Environments @($dev,$stable) -Inventory $empty }
    Invoke-Case 'Historical resources without declaration' { $old=[pscustomobject]@{Volumes=@('aydra-final-mysql-data');Containers=@();Networks=@()};Assert-AydraIsolation -Environments @($dev) -Inventory $old } -Reject
    Invoke-Case 'Distinct secret contents and keys' { Test-AydraPrivateIsolation @($dp,$sp) }
    Invoke-Case 'Same APP_KEY in separate files' {
        $original=[IO.File]::ReadAllText($stable.ExpectedEnvFile)
        try {Write-AydraText $stable.ExpectedEnvFile ([IO.File]::ReadAllText($dev.ExpectedEnvFile));Test-AydraPrivateIsolation @($dp,$sp)}finally{Write-AydraText $stable.ExpectedEnvFile $original}
    } -Reject
    Invoke-Case 'Same password in separate files' {
        $file=$stable.ExpectedSecrets.mysql_app_password;$original=[IO.File]::ReadAllText($file)
        try{Write-AydraText $file ([IO.File]::ReadAllText($dev.ExpectedSecrets.mysql_app_password));Test-AydraPrivateIsolation @($dp,$sp)}finally{Write-AydraText $file $original}
    } -Reject
    Invoke-Case 'Shared secret path' { $x=Private-Profile $stable;$x.SecretPaths=$stable.ExpectedSecrets.Clone();$x.SecretPaths.mysql_app_password=$dev.ExpectedSecrets.mysql_app_password;Test-AydraPrivateIsolation @($dp,$x) } -Reject
    Invoke-Case 'Shared application file' { $x=Private-Profile $stable;$x.ConfigPath=$dev.ExpectedEnvFile;Test-AydraPrivateIsolation @($dp,$x) } -Reject
    Invoke-Case 'Missing secret' { $x=Private-Profile $stable;$x.SecretPaths=$stable.ExpectedSecrets.Clone();$x.SecretPaths.redis_password=Join-Path $root 'missing.password';Test-AydraPrivateIsolation @($dp,$x) } -Reject
    Invoke-Case 'Missing DEV SMTP secret' { $x=Private-Profile $dev;$x.SecretPaths=$dev.ExpectedSecrets.Clone();$x.SecretPaths.gmail_password=Join-Path $root 'missing-gmail.password';Test-AydraPrivateIsolation @($x) } -Reject
    Invoke-Case 'Wrong project' { $x=Copy-Model $devModel;$x.name='aydra-final';Verify-Model $x $dev } -Reject
    Invoke-Case 'Historical volume reuse' { $x=Copy-Model $devModel;$x.volumes.'mysql-data'.name='aydra-final-mysql-data';Verify-Model $x $dev } -Reject
    Invoke-Case 'HTTP port mismatch' { $x=Copy-Model $devModel;$x.services.nginx.ports[0].published='80';Verify-Model $x $dev } -Reject
    Invoke-Case 'Wrong SMTP host' { $x=Copy-Model $devModel;$x.services.horizon.environment.MAIL_HOST='other.invalid';Verify-Model $x $dev } -Reject
    Invoke-Case 'SMTP TLS disabled' { $x=Copy-Model $devModel;$x.services.'php-fpm'.environment.MAIL_REQUIRE_TLS='false';Verify-Model $x $dev } -Reject
    Invoke-Case 'Unexpected SMTP sender' { $x=Copy-Model $devModel;$x.services.horizon.environment.MAIL_FROM_ADDRESS='other@example.test';Verify-Model $x $dev } -Reject
    Invoke-Case 'Wrong Redis prefix' { $x=Copy-Model $devModel;$x.services.horizon.environment.REDIS_PREFIX='aydra:stable:';Verify-Model $x $dev } -Reject
    Invoke-Case 'Forbidden extra network' { $x=Copy-Model $devModel;$x.networks|Add-Member -NotePropertyName 'unexpected' -NotePropertyValue ([pscustomobject]@{name='shared'});Verify-Model $x $dev } -Reject
    Invoke-Case 'Stable build forbidden' { $x=Copy-Model $stableModel;$x.services.'php-fpm'|Add-Member -NotePropertyName 'build' -NotePropertyValue ([pscustomobject]@{context='.'}) -Force;Verify-Model $x $stable } -Reject
    Invoke-Case 'Wrong inherited project name' {
        $previous=$env:COMPOSE_PROJECT_NAME
        try{$env:COMPOSE_PROJECT_NAME='aydra-final';$null=Get-AydraComposeConfiguration $dev}finally{$env:COMPOSE_PROJECT_NAME=$previous}
    } -Reject
    $alias=Join-Path $root 'fictitious-link.password'
    New-Item -ItemType HardLink -Path $alias -Target $dev.ExpectedSecrets.redis_password -ErrorAction Stop | Out-Null
    try { Invoke-Case 'Hard link to a secret' { $null=Get-AydraPrivateFile $alias } -Reject }
    finally { Remove-Item -LiteralPath $alias -Force -ErrorAction Stop }
    $aclFile=Join-Path $root 'acl-fixture.txt';Write-AydraText $aclFile 'fixture' -New
    $acl=Get-Acl -LiteralPath $aclFile
    $everyone=New-Object Security.Principal.SecurityIdentifier('S-1-1-0')
    $rule=New-Object Security.AccessControl.FileSystemAccessRule($everyone,'Read','Allow')
    $acl.AddAccessRule($rule);Set-Acl -LiteralPath $aclFile -AclObject $acl
    Invoke-Case 'World-readable file' { $null=Get-AydraPrivateFile $aclFile } -Reject
    Write-Host "`nRESULT: $passed passed; $failed failed" -ForegroundColor Cyan
    if($failed -gt 0){exit 1}
} catch { Write-Host 'Fixture preparation/config failed. No services were started.' -ForegroundColor Red;exit 1 }
finally { Write-Host "Fictitious fixture directory retained for inspection: $root" }
