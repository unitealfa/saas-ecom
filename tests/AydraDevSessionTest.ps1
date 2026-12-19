#Requires -Version 5.1
param([Parameter(Mandatory=$true)][string]$Module)
$ErrorActionPreference='Stop'
. $Module
$root = Join-Path ([IO.Path]::GetTempPath()) ('aydra-session-test-'+[guid]::NewGuid().ToString('N'))
function Assert-AydraNoDevWatcher($Root) {}
function Assert-AydraNoMaintenanceIncident($Root) {}
function Confirm-AydraDevStop { $script:prompts++; return $script:consent }
function Invoke-AydraDocker($Arguments) { if ($script:running) { return 'fake-dev-container' }; return '' }
function Stop-AydraProfile($Profile) { if ($Profile.Mode -cne 'dev') { throw 'Wrong mode' }; $script:stops++; $script:running=$false }
$script:prompts=0; $script:consent=$false; $script:stops=0; $script:running=$false
$event = New-AydraDevStopEvent $root
try {
    if ($event.WaitOne(0)) { throw 'New event signalled' }
    $duplicateRefused=$false
    try { $duplicate=New-AydraDevStopEvent $root; $duplicate.Dispose() } catch { $duplicateRefused=$true }
    if (-not $duplicateRefused) { throw 'Duplicate session accepted' }
    if ((Request-AydraDevTakeover $root) -cne 'cancelled' -or $event.WaitOne(0)) { throw 'Cancellation changed the session' }
    $probe=Open-AydraDevStopEvent $root
    try { $null=$probe.Set(); if (-not $event.WaitOne(0)) { throw 'Cooperative signal failed' } } finally { $probe.Dispose() }
} finally { $event.Dispose() }
if ($null -ne (Open-AydraDevStopEvent $root)) { throw 'Session event leaked' }
$profile=[pscustomobject]@{Mode='dev';Initialized=$true}
if ((Request-AydraDevTakeover $root) -cne 'none') { throw 'Unexpected session' }
$script:running=$true
if ((Stop-AydraDevBeforeOperation $profile $root $false) -or $script:stops -ne 0) { throw 'Refusal stopped DEV' }
$script:consent=$true
if (-not (Stop-AydraDevBeforeOperation $profile $root $false) -or $script:stops -ne 1 -or $script:running) { throw 'Consent failed' }
$script:running=$true; $before=$script:prompts
if (-not (Stop-AydraDevBeforeOperation $profile $root $true) -or $script:prompts -ne $before -or $script:stops -ne 2) { throw 'Duplicate prompt' }
Write-Host '[PASS] DEV_SESSION_CONTROL (simulated Docker)'
