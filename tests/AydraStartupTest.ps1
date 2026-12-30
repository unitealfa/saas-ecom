#Requires -Version 5.1
param([Parameter(Mandatory=$true)][string]$Module)
$ErrorActionPreference='Stop'
. $Module
$maintenancePath = Join-Path (Split-Path -Parent $Module) 'AydraMaintenance.ps1'
$maintenanceSource = [IO.File]::ReadAllText($maintenancePath)
if ($maintenanceSource -notmatch '\$startup -and \[bool\]\$StartupState\.automatic -and \(\$pending\.Count -gt 0 -or') { throw 'Automatic DEV startup must rehearse pending central migrations.' }
if ($maintenanceSource -match 'New central migrations require explicit review') { throw 'Automatic DEV startup still requires migration review input.' }
if ($maintenanceSource -notmatch "Type REHEARSE" -or $maintenanceSource -notmatch "Type APPLY-DEV") { throw 'Explicit maintenance commands must retain their confirmations.' }
if ((Get-AydraStartupRefusal @('A9 refused: Seeder review required: SamexShippingRateSeeder.php')) -cne 'A9 refused: Seeder review required: SamexShippingRateSeeder.php') { throw 'A9 refusal detail was not preserved' }
if (Get-AydraStartupRefusal @('A9 refused: password=private-value')) { throw 'A9 refusal exposed an unsafe diagnostic' }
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
$script:expectAuto=$true
$script:freeScenario=@('ready')
$script:freeCalls=0
$script:order=@()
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
function Invoke-AydraMaintenance($Profile,$Root,$Repo,[switch]$Apply,[switch]$SeedPending,[switch]$FreePlanUpgrade,[hashtable]$StartupState) {
    if (-not $Apply -or ($SeedPending -eq $FreePlanUpgrade)) { throw 'Expected one maintenance mode' }
    if ([bool]$StartupState.automatic -ne $script:expectAuto) { throw 'Wrong startup confirmation mode' }
    if ($FreePlanUpgrade) {
        $script:order += 'free'
        $StartupState.status=$script:freeScenario[[Math]::Min($script:freeCalls,$script:freeScenario.Count-1)]
        $script:freeCalls++
    } else {
        $script:order += 'additive'
        $StartupState.status=$script:scenario[$script:calls]
        $script:calls++
    }
    if ($StartupState.status -ceq 'ready') { $StartupState.server='d2f0500f-f1a6-11f1-b246-ba9525548008'; $StartupState.data_fingerprint=$script:data }
}
function Write-AydraText($Path,$Text) { [IO.File]::WriteAllText($Path,$Text) }
function Case($states,[int]$expected,[bool]$success,[switch]$ReadOnly,[switch]$Manual) {
    $script:expectAuto=(-not $ReadOnly -and -not $Manual)
    $script:scenario=@($states); $script:calls=0; $script:freeScenario=@('ready'); $script:freeCalls=0; $script:order=@(); $ok=$false
    try { $proof=Invoke-AydraStartupMaintenance $profile $script:root $repo -ReadOnly:$ReadOnly -Manual:$Manual; $ok=($proof.status -ceq 'ready') } catch { if ($success) { throw } }
    if ($ok -ne $success -or $script:calls -ne $expected) { throw 'A9 controller test failed' }
}
try {
    Case @('ready') 1 $true
    Case @('central_applied','ready') 2 $true
    Case @('seeders_applied','ready') 2 $true
    Case @('central_applied','seeders_applied','ready') 3 $true
    Case @('cancelled') 1 $false
    Case @('central_applied','cancelled') 2 $false
    Case @('central_applied','central_applied','central_applied','central_applied','central_applied') 5 $false
    Case @('ready') 1 $true -ReadOnly
    Case @('central_applied','ready') 1 $false -ReadOnly
    Case @('seeders_applied','ready') 1 $false -ReadOnly
    [IO.File]::WriteAllText((Join-Path $dir 'data-source-review.txt'),('C'*64))
    Case @('ready') 1 $false -ReadOnly
    Case @('ready') 1 $true
    if ([IO.File]::ReadAllText((Join-Path $dir 'data-source-review.txt')) -cne $script:data) { throw 'Automatic source approval missing' }
    Case @('ready') 1 $true -Manual
    $script:scenario=@('ready','ready'); $script:calls=0; $script:freeScenario=@('seeders_applied','ready'); $script:freeCalls=0; $script:order=@(); $script:expectAuto=$true
    $proof=Invoke-AydraStartupMaintenance $profile $script:root $repo
    if ($proof.status -cne 'ready' -or ($script:order -join ',') -cne 'additive,free,additive,free') { throw 'Free plan execution order invalid' }
    $script:scenario=@('ready'); $script:calls=0; $script:freeScenario=@('cancelled'); $script:freeCalls=0; $script:order=@()
    $refused=$false; try { Invoke-AydraStartupMaintenance $profile $script:root $repo | Out-Null } catch { $refused=$true }
    if (-not $refused -or ($script:order -join ',') -cne 'additive,free') { throw 'Failed free plan was not refused' }
    $script:running='running'; Case @('ready') 0 $false
    Write-Host '[PASS] A9_CONTROLLER_MOCK_TESTS (14)'
} finally { Remove-Item -LiteralPath $script:root -Recurse -Force }
