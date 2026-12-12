#Requires -Version 5.1
param([Parameter(Mandatory=$true)][string]$Module)
$ErrorActionPreference='Stop'
. $Module
$script:scenario=@()
$script:calls=0
$script:root=Join-Path ([IO.Path]::GetTempPath()) ('aydra-a9-test-'+[guid]::NewGuid().ToString('N'))
$dir=Join-Path $script:root 'dev'
New-Item -ItemType Directory -Path $dir -Force | Out-Null
$repo=Join-Path $script:root 'repo'
New-Item -ItemType Directory -Path (Join-Path $repo 'deployment/docker') -Force | Out-Null
# The real maintenance module is not invoked in this test.
[IO.File]::WriteAllText((Join-Path $repo 'deployment/docker/AydraMaintenance.ps1'),'')
$profile=[pscustomobject]@{Mode='dev';Initialized=$true;Directory=$dir}
$script:hash='a'*64
$script:data='B'*64
$script:running=''
[IO.File]::WriteAllText((Join-Path $dir 'data-source-review.txt'),$script:data)
function Get-AydraPrivateFile($path) {
    $item = Get-Item -LiteralPath $path -ErrorAction Stop
    if ($item.PSIsContainer) { throw 'Mock expected a file' }
    return [pscustomobject]@{Path=$item.FullName}
}
function Assert-AydraNoDevWatcher($root) {}
function Assert-AydraNoInterruptedSync($root) {}
function Assert-AydraDevDataReview($root) {}
function Get-AydraDevDataFingerprint { $script:data }
function Invoke-AydraDocker($arguments) { return [string]$script:running }
function Get-AydraStartupInputs($Repo,$Root,$Server) { return $script:hash }
function Invoke-AydraMaintenance($Profile,$Root,$Repo,[switch]$Apply,[switch]$SeedPending,[hashtable]$StartupState) {
    if (-not $Apply -or -not $SeedPending) { throw 'Expected explicit maintenance mode' }
    $StartupState.status=$script:scenario[$script:calls]
    $script:calls++
    if ($StartupState.status -ceq 'ready') { $StartupState.server='d2f0500f-f1a6-11f1-b246-ba9525548008'; $StartupState.data_fingerprint=$script:data }
}
function Case($states,[int]$expected,[bool]$success,[switch]$ReadOnly) {
    $script:scenario=@($states); $script:calls=0; $ok=$false
    try { $proof=Invoke-AydraStartupMaintenance $profile $script:root $repo -ReadOnly:$ReadOnly; $ok=($proof.status -ceq 'ready') } catch { if ($success) { throw } }
    if ($ok -ne $success -or $script:calls -ne $expected) { throw 'A9 controller test failed' }
}
try {
    Case @('ready') 1 $true
    Case @('central_applied','ready') 2 $true
    Case @('seeders_applied','ready') 2 $true
    Case @('central_applied','seeders_applied','ready') 3 $true
    Case @('cancelled') 1 $false
    Case @('central_applied','cancelled') 2 $false
    Case @('central_applied','central_applied','central_applied') 3 $false
    Case @('ready') 1 $true -ReadOnly
    Case @('central_applied','ready') 1 $false -ReadOnly
    Case @('seeders_applied','ready') 1 $false -ReadOnly
    [IO.File]::WriteAllText((Join-Path $dir 'data-source-review.txt'),('C'*64))
    Case @('ready') 1 $false -ReadOnly
    $script:running='running'; Case @('ready') 0 $false
    Write-Host '[PASS] A9_CONTROLLER_MOCK_TESTS (12)'
} finally { Remove-Item -LiteralPath $script:root -Recurse -Force }
