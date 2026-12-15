#Requires -Version 5.1
param([Parameter(Mandatory=$true)][string]$Module)
$ErrorActionPreference = 'Stop'
. $Module
$root = Join-Path ([IO.Path]::GetTempPath()) ('aydra-free-plan-test-'+[guid]::NewGuid().ToString('N'))
$repo = Join-Path $root 'repo'
$folder = Join-Path $repo 'deployment/docker'
New-Item -ItemType Directory -Path $folder -Force | Out-Null
[IO.File]::WriteAllText((Join-Path $folder 'AydraDevPlan.ps1'), '')
[IO.File]::WriteAllText((Join-Path $folder 'AydraDevPrepare.ps1'), @'
function Invoke-AydraDevPrepare {
    param($Profile,$Root,$Repo,$Fingerprint,[switch]$MaintenancePlan,[switch]$StartupInspection,[switch]$CheckFreePlan)
    if (-not $CheckFreePlan) { throw 'Free plan inspection not requested.' }
    [pscustomobject]@{kind='dev_data_state_snapshot';free_plan_ready=$true;databases=[pscustomobject]@{aydra=[pscustomobject]@{pending=@();applied=[pscustomobject]@{}}}}
}
'@)
function Assert-AydraNoDevWatcher($Root) {}
function Assert-AydraNoInterruptedSync($Root) {}
function Get-AydraDevBuildFingerprint { 'fixture' }
function Invoke-AydraDocker { '' }
$profile = [pscustomobject]@{Mode='dev';Initialized=$true;Directory=$root}
try {
    Invoke-AydraMaintenance -Profile $profile -Root $root -Repo $repo -FreePlanUpgrade -Apply
    $rejected = $false
    try { Invoke-AydraMaintenance -Profile $profile -Root $root -Repo $repo -FreePlanUpgrade -SeedPending -Apply }
    catch { $rejected = $true }
    if (-not $rejected) { throw 'Mixed free plan and additive seeders were not rejected.' }
    Write-Host '[PASS] FREE_PLAN_ORCHESTRATION_NOOP_AND_ISOLATION'
} finally {
    if ([IO.Path]::GetDirectoryName([IO.Path]::GetFullPath($root)) -cne [IO.Path]::GetTempPath().TrimEnd('\','/')) { throw 'Unexpected test directory.' }
    Remove-Item -LiteralPath $root -Recurse -Force
}
