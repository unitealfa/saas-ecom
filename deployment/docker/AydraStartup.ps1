#Requires -Version 5.1
# A9 startup runs under the existing launcher's operation lock. No nested launcher.
function Get-AydraStartupInputs([string]$Repo,[string]$Root,[string]$Server) {
    $python = Get-Command python.exe -CommandType Application -ErrorAction Stop | Select-Object -First 1
    $argsList = @('-B',(Join-Path $Repo 'deployment/docker/AydraStartup.py'),'--repo',$Repo)
    if ($Root) { $argsList += @('--root',$Root) }
    if ($Server) { $argsList += @('--server',$Server) }
    if ($Root -and $script:AydraSyncRecoveryHash) { $argsList += @('--sync-recovery-sha',$script:AydraSyncRecoveryHash) }
    $result = @(& $python.Source @argsList)
    if ($LASTEXITCODE -ne 0 -or $result.Count -ne 1 -or $result[0] -cnotmatch '^[0-9a-f]{64}$') { throw 'A9 startup checks refused. Review sources or recover-maintenance.' }
    return $result[0]
}
function Assert-AydraStartupInputs([string]$Repo,[string]$Expected) {
    if ($Expected -cnotmatch '^[0-9a-f]{64}$' -or (Get-AydraStartupInputs $Repo) -cne $Expected) { throw 'A9 source inputs changed; startup/maintenance refused.' }
}
function Assert-AydraStartupProof($Proof,[string]$Root,[string]$Repo) {
    Assert-AydraNoInterruptedSync $Root
    Assert-AydraDevDataReview $Root
    if (-not $Proof -or $Proof.status -cne 'ready' -or $Proof.server -cnotmatch '^[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}$' -or (Get-AydraStartupInputs $Repo $Root $Proof.server) -cne $Proof.inputs) { throw 'A9 startup proof invalid or sources changed. Restart DEV command.' }
    if ((Get-AydraDevDataFingerprint) -cne $Proof.data_fingerprint) { throw 'A9 data fingerprint changed.' }
}
function Invoke-AydraStartupMaintenance($Profile,[string]$Root,[string]$Repo,[switch]$ReadOnly) {
    if ($Profile.Mode -cne 'dev' -or -not $Profile.Initialized) { throw 'A9 requires initialized DEV.' }
    if ($script:AydraSyncRecoveryHash -and -not $ReadOnly) { throw 'DEV sync recovery allows read-only A9 only.' }
    Assert-AydraNoDevWatcher $Root
    Assert-AydraNoInterruptedSync $Root
    if ((Invoke-AydraDocker @('ps','-q','--filter','label=com.docker.compose.project=aydra-dev')).Trim()) { throw 'A9 requires stopped DEV. Use stop dev, then dev again.' }
    $initial = Get-AydraStartupInputs $Repo $Root
    . (Join-Path $Repo 'deployment/docker/AydraMaintenance.ps1')
    # Maximum: central migration batch, separate additive seeder batch, final read-only check.
    for ($pass=0; $pass -lt 3; $pass++) {
        $state = @{status='cancelled';inputs=$initial;read_only=[bool]$ReadOnly}
        if ($pass -gt 0 -and (Get-AydraStartupInputs $Repo $Root) -cne $initial) { throw 'A9 sources changed between maintenance stages.' }
        Invoke-AydraMaintenance -Profile $Profile -Root $Root -Repo $Repo -Apply -SeedPending -StartupState $state | Out-Host
        if ($state.status -ceq 'ready') {
            $record = Join-Path $Profile.Directory 'data-source-review.txt'
            $approved = if (Test-Path -LiteralPath $record) { [IO.File]::ReadAllText((Get-AydraPrivateFile $record).Path).Trim() } else { '' }
            if ($approved -cne $state.data_fingerprint) {
                if ($ReadOnly) { throw 'A9 source approval required. DEV remains stopped; run dev explicitly.' }
                Write-Host 'Review the reported data source changes. Tenant migrations still use Laravel deployments.' -ForegroundColor Yellow
                if ([Console]::IsInputRedirected -or (Read-Host 'Approve reviewed database sources for startup? Type APPROVE-DATA') -cne 'APPROVE-DATA') { throw 'A9 source approval cancelled; DEV remains stopped.' }
                if ((Get-AydraStartupInputs $Repo $Root $state.server) -cne $initial -or (Get-AydraDevDataFingerprint) -cne $state.data_fingerprint) { throw 'Sources changed after review.' }
                Write-AydraText $record $state.data_fingerprint
                Write-Host '[PASS] A9_DATA_SOURCE_REVIEW_APPROVED' -ForegroundColor Green
            }
            Write-Host '[PASS] A9_STARTUP_PREFLIGHT_READY' -ForegroundColor Green
            return $state
        }
        if ($ReadOnly) { throw 'A9 reconciliation requires explicit maintenance. DEV remains stopped.' }
        if ($state.status -cnotin @('central_applied','seeders_applied')) { throw 'A9 maintenance cancelled or not verified. DEV remains stopped.' }
    }
    throw 'A9 maintenance stage limit exceeded; DEV remains stopped.'
}
