#Requires -Version 5.1
param([Parameter(Mandatory=$true)][string]$Module)
$ErrorActionPreference='Stop'
. $Module
$script:guardFails=$false
$script:sourceChanges=$false
$script:healthFails=$false
$script:healthCalls=0
function Assert-AydraNoDevWatcher($Root) {}
function Assert-AydraNoInterruptedSync($Root) { if ($script:guardFails) { throw 'mock interrupted sync' } }
function Assert-AydraNoMaintenanceIncident($Root) {}
function Assert-AydraDevDataReview($Root) {}
function Get-AydraStartupInputs($Repo,$Root) { if ($script:sourceChanges) { return 'changed' }; return 'expected' }
function Show-AydraReady($Profile) { $script:healthCalls++; if ($script:healthFails) { throw 'mock failed health' } }
function Check($Condition,[string]$Message) { if (-not $Condition) { throw $Message } }
function MustFail([scriptblock]$Action,[string]$Message) {
    $failed=$false
    try { $null=& $Action } catch { $failed=$true }
    Check $failed $Message
}
$profile=[pscustomobject]@{Mode='dev'}
$r=Invoke-AydraOptionalDemoReadOnly -Profile $profile -Root 'mock' -Repo 'mock' -Expected 'expected' -Action { 'probe-ok' }
Check ($r.available -and $r.output -ceq 'probe-ok' -and $script:healthCalls -eq 0) 'Successful probe changed'
$r=Invoke-AydraOptionalDemoReadOnly -Profile $profile -Root 'mock' -Repo 'mock' -Expected 'expected' -Action { throw 'mock optional probe failure' }
Check ((-not $r.available) -and $null -eq $r.output -and $script:healthCalls -eq 1) 'Optional failed probe not safely skipped'
MustFail { Invoke-AydraOptionalDemoReadOnly -Profile $profile -Root 'mock' -Repo 'mock' -Expected 'expected' -Manual -Action { throw 'mock failure' } } 'Manual mode swallowed failure'
$script:guardFails=$true
MustFail { Invoke-AydraOptionalDemoReadOnly -Profile $profile -Root 'mock' -Repo 'mock' -Expected 'expected' -Action { throw 'mock failure' } } 'Incident swallowed'
$script:guardFails=$false
$script:sourceChanges=$true
MustFail { Invoke-AydraOptionalDemoReadOnly -Profile $profile -Root 'mock' -Repo 'mock' -Expected 'expected' -Action { throw 'mock failure' } } 'Source change swallowed'
$script:sourceChanges=$false
$script:healthFails=$true
MustFail { Invoke-AydraOptionalDemoReadOnly -Profile $profile -Root 'mock' -Repo 'mock' -Expected 'expected' -Action { throw 'mock failure' } } 'Health failure swallowed'
Write-Host '[PASS] OPTIONAL_DEMO_READ_ONLY (6 simulated scenarios)' -ForegroundColor Green
