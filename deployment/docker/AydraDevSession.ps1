#Requires -Version 5.1
# Cooperative stop for the one managed DEV session. No process termination or lock removal.
function Get-AydraDevStopEventName([string]$Root) {
    $identity = [IO.Path]::GetFullPath($Root).TrimEnd([char[]]@('\','/')).ToUpperInvariant()
    $sha = [Security.Cryptography.SHA256]::Create()
    try { $hash = [BitConverter]::ToString($sha.ComputeHash([Text.Encoding]::UTF8.GetBytes($identity))).Replace('-','') }
    finally { $sha.Dispose() }
    return "Local\AydraDevStop-$hash"
}
function Open-AydraDevStopEvent([string]$Root) {
    $event = $null
    if ([Threading.EventWaitHandle]::TryOpenExisting((Get-AydraDevStopEventName $Root), [ref]$event)) { return $event }
    return $null
}
function New-AydraDevStopEvent([string]$Root) {
    $created = $false
    $event = [Threading.EventWaitHandle]::new($false,[Threading.EventResetMode]::ManualReset,(Get-AydraDevStopEventName $Root),[ref]$created)
    if (-not $created) { $event.Dispose(); throw 'Another managed DEV session already owns its stop event.' }
    return $event
}
function Confirm-AydraDevStop {
    Write-Warning 'Une session DEV est deja en cours. Son arret gracieux est necessaire avant cette operation.'
    if ([Console]::IsInputRedirected) { throw 'Confirmation O/N requise dans un terminal interactif.' }
    do { $answer = (Read-Host 'Arreter cette session DEV ? (O/N) [N]').Trim().ToUpperInvariant() } while ($answer -notin @('O','N',''))
    return ($answer -ceq 'O')
}
function Request-AydraDevTakeover([string]$Root,[switch]$ExplicitStop) {
    $event = Open-AydraDevStopEvent $Root
    if ($null -eq $event) {
        # An older watcher or an inaccessible lock cannot be safely signalled.
        Assert-AydraNoDevWatcher $Root
        return 'none'
    }
    try {
        Assert-AydraNoMaintenanceIncident $Root
        if (-not $ExplicitStop -and -not (Confirm-AydraDevStop)) { Write-Host 'Operation annulee. Session DEV conservee.'; return 'cancelled' }
        $null = $event.Set()
        Write-Host 'Arret DEV demande. Le lot actif se termine avant fermeture.'
    } finally { $event.Dispose() }
    # Never hold operation.lock here: the original launcher needs it to stop Docker.
    $clock = [Diagnostics.Stopwatch]::StartNew()
    while ($true) {
        $probe = Open-AydraDevStopEvent $Root
        if ($null -eq $probe) { break }
        $probe.Dispose()
        if ($clock.Elapsed.TotalSeconds -ge 600) { throw 'Arret DEV encore en cours. Aucun processus force; relancer apres sa fermeture.' }
        Start-Sleep -Milliseconds 500
    }
    Assert-AydraNoDevWatcher $Root
    Assert-AydraNoMaintenanceIncident $Root
    return 'approved'
}
function Stop-AydraDevBeforeOperation($Profile,[string]$Root,[bool]$AlreadyApproved) {
    if ($Profile.Mode -cne 'dev' -or -not $Profile.Initialized) { throw 'Initialized DEV profile required.' }
    Assert-AydraNoDevWatcher $Root
    Assert-AydraNoMaintenanceIncident $Root
    $other = Open-AydraDevStopEvent $Root
    if ($null -ne $other) { $other.Dispose(); throw 'A new DEV session appeared; operation refused.' }
    if (-not (Invoke-AydraDocker @('ps','-q','--filter','label=com.docker.compose.project=aydra-dev')).Trim()) { return $true }
    if (-not $AlreadyApproved -and -not (Confirm-AydraDevStop)) { Write-Host 'Operation annulee. Conteneurs DEV conserves.'; return $false }
    Stop-AydraProfile $Profile
    if ((Invoke-AydraDocker @('ps','-q','--filter','label=com.docker.compose.project=aydra-dev')).Trim()) { throw 'DEV still running; operation refused.' }
    Assert-AydraNoDevWatcher $Root
    return $true
}
