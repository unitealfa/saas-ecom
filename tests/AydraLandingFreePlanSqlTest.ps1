#Requires -Version 5.1
param([Parameter(Mandatory=$true)][string]$Module)
$ErrorActionPreference = 'Stop'
. $Module
# Pure query generation. No Docker, database or private file access.
function Assert-Contains([string]$Sql,[string]$Text) {
    if (-not $Sql.Contains($Text)) { throw "Expected SQL predicate missing: $Text" }
}
function Assert-Refused($Json) {
    $refused = $false
    try { $null = Get-AydraLandingFreePlanSql ($Json | ConvertFrom-Json) } catch { $refused = $true }
    if (-not $refused) { throw 'Invalid proof accepted.' }
}
$sql = Get-AydraLandingFreePlanSql ('{"features":1,"landing_grants":{"landing_pages":null,"landing_page_urls_per_page":null}}' | ConvertFrom-Json)
Assert-Contains $sql "AND NOT EXISTS (SELECT 1 FROM aydra.plan_features pf JOIN aydra.features f ON f.id=pf.feature_id WHERE pf.plan_id=p.id AND f.code='landing_pages')"
Assert-Contains $sql "AND NOT EXISTS (SELECT 1 FROM aydra.plan_features pf JOIN aydra.features f ON f.id=pf.feature_id WHERE pf.plan_id=p.id AND f.code='landing_page_urls_per_page')"
Assert-Contains $sql 'pf.plan_id=p.id)=1'
$sql = Get-AydraLandingFreePlanSql ('{"features":3,"landing_grants":{"landing_pages":{"is_active":1,"limit":3},"landing_page_urls_per_page":{"is_active":0,"limit":0}}}' | ConvertFrom-Json)
Assert-Contains $sql 'pf.is_active=1 AND pf.`limit`=3'
Assert-Contains $sql 'pf.is_active=0 AND pf.`limit`=0'
$sql = Get-AydraLandingFreePlanSql ('{"features":2,"landing_grants":{"landing_pages":{"is_active":1,"limit":null},"landing_page_urls_per_page":null}}' | ConvertFrom-Json)
Assert-Contains $sql 'pf.is_active=1 AND pf.`limit` IS NULL'
Assert-Refused '{"features":1,"landing_grants":{}}'
Assert-Refused '{"features":2,"landing_grants":{"landing_pages":{"is_active":1,"limit":"3 OR 1=1"},"landing_page_urls_per_page":null}}'
Assert-Refused '{"features":2,"landing_grants":{"landing_pages":{"is_active":true,"limit":3},"landing_page_urls_per_page":null}}'
Assert-Refused '{"features":2,"landing_grants":{"landing_pages":{"is_active":1,"limit":-1},"landing_page_urls_per_page":null}}'
Write-Host '[PASS] LANDING_FREE_PLAN_SQL_GENERATION'
