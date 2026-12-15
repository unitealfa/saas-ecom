#Requires -Version 5.1
param([Parameter(Mandatory=$true)][string]$Module)
$ErrorActionPreference = 'Stop'
. $Module
$script:root = Join-Path ([IO.Path]::GetTempPath()) ('aydra-finalize-test-'+[guid]::NewGuid().ToString('N'))
$script:repo = Join-Path $script:root 'repo'
$script:dev = Join-Path $script:root 'dev'
$script:run = 'a'*32
$script:id = 'b'*64
$script:marker = Join-Path $script:root 'a6-maintenance-incomplete.json'
New-Item -ItemType Directory -Force -Path $script:dev,(Join-Path $script:repo 'deployment/docker') | Out-Null
$recovery = @'
import json, os, sys
if os.environ.get('AYDRA_MOCK_BAD_RECEIPT') == '1': sys.exit(2)
print(json.dumps({'state':'completion_recorded_database_recheck_required','marker_present':True,'run_id':'a'*32,'backup':'backup-20261214-212602-74a42e25','server_uuid':'11111111-1111-1111-1111-111111111111'}))
'@
$history = @'
import os, pathlib, sys
assert pathlib.Path(os.environ['AYDRA_MOCK_MARKER']).exists(), 'marker removed before history'
if os.environ.get('AYDRA_MOCK_BAD_HISTORY') == '1': sys.exit(3)
p=pathlib.Path(sys.argv[sys.argv.index('--recovery-snapshot')+1]); p.write_text('{}', encoding='utf8')
print('[PASS] A6_RECOVERY_SNAPSHOT_VERIFIED')
'@
[IO.File]::WriteAllText((Join-Path $script:repo 'deployment/docker/AydraMaintenanceRecovery.py'),$recovery)
[IO.File]::WriteAllText((Join-Path $script:repo 'deployment/docker/AydraMaintenanceHistory.py'),$history)
$env:AYDRA_MOCK_MARKER=$script:marker
$script:running=$false
$script:scenario=''
$script:sqlCalls=0
$script:events=@()
function Assert-AydraNoDevWatcher($Root) {}
function Get-AydraPrivateFile($Path) { $f=Get-Item -LiteralPath $Path -ErrorAction Stop; [pscustomobject]@{Path=$f.FullName} }
function Get-AydraProfile($Mode,$Root,$Repo) { [pscustomobject]@{Initialized=$true;Directory=$script:dev;VolumeNames=[pscustomobject]@{Mysql='aydra-dev-mysql-data'}} }
function Assert-AydraBackupIntegrity($Profile,$BackupDirectory) {}
function Get-AydraDevDataFingerprint { 'C'*64 }
function Get-AydraPlanContainer($Service) { [pscustomobject]@{Id=$script:id} }
function Get-AydraPlanServer($Container) { [pscustomobject]@{Uuid=$(if($script:scenario -eq 'server'){'22222222-2222-2222-2222-222222222222'}else{'11111111-1111-1111-1111-111111111111'});Schemas=@('aydra')} }
function Invoke-AydraRootSql($Profile,[string]$Sql) {
    $script:sqlCalls++
    if ($Sql -match 'FROM aydra.plans') { if ($script:scenario -eq 'offer') { return '0' }; return '1' }
    if ($Sql -match 'COUNT\(\*\) FROM') { return '1' }
    if ($Sql -match '\.migrations') { return '001_old' }
    throw 'Unexpected SQL in simulation.'
}
function Invoke-AydraDocker {
    param([string[]]$Arguments,[int]$Timeout=120,[switch]$Interactive)
    $action=$Arguments[0]
    if ($action -eq 'start') { $script:events+='start'; $script:running=$true; return '' }
    if ($action -eq 'stop') { $script:events+='stop'; $script:running=$false; return '' }
    if ($action -eq 'ps') { if ($Arguments -contains '-aq') { return $script:id }; return '' }
    if ($action -eq 'network') {
        $containers=@{}; if ($script:running) { $containers[$script:id]=@{} }
        return (@{Id='network-id';Internal=$true;Labels=@{'com.docker.compose.project'='aydra-dev'};Containers=$containers} | ConvertTo-Json -Depth 8 -Compress)
    }
    if ($action -eq 'inspect') {
        $state=if($script:running){'running'}else{'exited'}
        return (@{Id=$script:id;Name='/aydra-dev-mysql-1';Image='image-id';Config=@{Labels=@{'com.docker.compose.project'='aydra-dev';'com.docker.compose.service'='mysql'}};State=@{Status=$state;Running=$script:running;ExitCode=0;OOMKilled=$false;Health=@{Status='healthy'}};HostConfig=@{Privileged=$false;PortBindings=$null};Mounts=@(@{Type='volume';Name='aydra-dev-mysql-data';Destination='/var/lib/mysql'});NetworkSettings=@{Networks=@{'aydra-dev_backend'=@{NetworkID='network-id'}}}} | ConvertTo-Json -Depth 12 -Compress)
    }
    throw 'Unexpected Docker command in simulation.'
}
function Set-Fixture {
    $script:running=$false; $script:events=@(); $script:sqlCalls=0
    $plan=@{free_plan_upgrade=$true;seed_country=$false;seed_additive=@();snapshot=@{data_fingerprint=('C'*64);databases=@{aydra=@{pending=@();applied=@{'001_old'=@{}}}}}}
    $done=@{recorded_at='2026-12-14T21:29:20Z';intent=@{mysql_id=$script:id;network_id='network-id'};result=@{free_plan_upgrade=@{created=1;features=6};business_counts=@{'aydra.users'=1;'aydra.tenants'=1}};free_plan_final_checks=@{default_plan=$true;migration_ledger=$true;backup_integrity=$true}}
    $prefix=Join-Path $script:dev "maintenance-$script:run"
    [IO.File]::WriteAllText("$prefix-plan.json",($plan|ConvertTo-Json -Depth 20 -Compress))
    [IO.File]::WriteAllText("$prefix-completed.json",($done|ConvertTo-Json -Depth 20 -Compress))
    [IO.File]::WriteAllText("$prefix-clone.json",(@{result=@{business_counts=$done.result.business_counts}}|ConvertTo-Json -Depth 20 -Compress))
    [IO.File]::WriteAllText((Join-Path $script:dev "free-plan-$script:run.json"),'{}')
    [IO.File]::WriteAllText($script:marker,'marker')
    $backup=Join-Path $script:dev 'backup-20261214-212602-74a42e25'; New-Item -ItemType Directory -Force $backup | Out-Null
    [IO.File]::WriteAllText((Join-Path $backup 'restore-metadata.json'),(@{volumes=@{mysql='aydra-dev-mysql-data'};engines=@{mysql=@{image_id='image-id'}}}|ConvertTo-Json -Depth 10 -Compress))
}
try {
    foreach($case in @('receipt','server','offer','history','success')) {
        Set-Fixture; $script:scenario=$case
        $env:AYDRA_MOCK_BAD_RECEIPT=if($case -eq 'receipt'){'1'}else{'0'}
        $env:AYDRA_MOCK_BAD_HISTORY=if($case -eq 'history'){'1'}else{'0'}
        $ok=$true; try { Invoke-AydraFinalizeFreePlanMaintenance $script:root $script:repo } catch { $ok=$false }
        if ($ok -ne ($case -eq 'success')) { throw "Unexpected result: $case" }
        if ((Test-Path $script:marker) -eq $ok) { throw "Marker invariant failed: $case" }
        if ($case -eq 'success' -and -not (Test-Path (Join-Path $script:root "a6-maintenance-recovered-$script:run.json"))) { throw 'Archive missing.' }
        if ($case -eq 'receipt' -and $script:events.Count -ne 0) { throw 'MySQL started with invalid receipt.' }
        if ($case -eq 'server' -and $script:sqlCalls -ne 0) { throw 'SQL executed with wrong server.' }
        if ($script:running) { throw 'MySQL not stopped.' }
        Write-Host "[PASS] $case"
    }
    $ok=$true; try { Invoke-AydraFinalizeFreePlanMaintenance $script:root $script:repo } catch { $ok=$false }
    if ($ok) { throw 'Repeated finalization without marker should be refused safely.' }
    Write-Host '[PASS] safe repeated finalization'
} finally {
    Remove-Item Env:AYDRA_MOCK_MARKER,Env:AYDRA_MOCK_BAD_RECEIPT,Env:AYDRA_MOCK_BAD_HISTORY -ErrorAction SilentlyContinue
    if ([IO.Path]::GetDirectoryName([IO.Path]::GetFullPath($script:root)) -cne [IO.Path]::GetTempPath().TrimEnd('\','/')) { throw 'Unexpected test directory.' }
    Remove-Item -LiteralPath $script:root -Recurse -Force
}
