# Note sur la procédure historique

La sonde ci-dessous vise l’ancien montage Herd/Docker et ne valide pas automatiquement l’architecture `compose.final.yml`. Le repli MySQL d?pend de `AYDRA_REFERENCE_CACHE_DIRECT_READS` dans la configuration du profil ; consulter `Workers-Docker-Locaux.md` avant toute reprise. Ne pas exécuter la sonde historique contre les volumes définitifs.

# Verification manuelle du partage Windows / Docker

Sonde a executer sur le volume partage. Elle utilise uniquement des processus PHP et des fichiers jetables sous storage/framework/testing, sans base de donnees. Elle complete les tests Laravel et ne les remplace pas.

Apres revue et installation du correctif, identifier le conteneur account-mail avec `docker ps`, puis executer :

```powershell
cd C:\Users\habou\Herd\aydra
$aydraPhp = 'C:\Users\habou\.config\herd\bin\php85\php.exe'
$containers = @(docker ps --filter 'label=com.docker.compose.service=account-mail' --format '{{.ID}}')
if ($containers.Count -ne 1) { throw 'Un seul conteneur account-mail Aydra doit être actif.' }
$container = $containers[0]
$nonce = [guid]::NewGuid().ToString('N')
$probe = Join-Path (Get-Location) ("storage/framework/testing/probe-$nonce.php")
New-Item -ItemType Directory -Force -Path (Split-Path $probe) | Out-Null
$code = @'
<?php
require dirname(__DIR__, 3).'/app/Services/ReferenceCacheGeneration.php';
use App\Services\ReferenceCacheGeneration;
if ($argv[2] === 'config') {
    $root = dirname(__DIR__, 3);
    require $root.'/vendor/autoload.php';
    $app = require $root.'/bootstrap/app.php';
    $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
    echo json_encode([
        'cache' => config('central.reference_cache'),
        'database' => config('database.connections.'.config('tenancy.database.central_connection').'.database'),
    ], JSON_THROW_ON_ERROR).PHP_EOL;
    exit(0);
}
$id = ReferenceCacheGeneration::identity('interop', 'database', 'catalog', 1, 'tenant');
$directory = __DIR__.'/probe-data-'.$argv[1];
$cache = new ReferenceCacheGeneration($directory);
if ($argv[2] === 'rebuild') {
    $attempt = 0;
    $result = $cache->remember($id, 'race', 60, function () use (&$attempt, $directory): array {
        if (++$attempt === 1) {
            touch($directory.'/rebuild-ready');
            $deadline = microtime(true) + 30;
            while (! is_file($directory.'/rebuild-resume')) {
                if (microtime(true) >= $deadline) { throw new RuntimeException('Rebuild timed out'); }
                usleep(50000);
                clearstatcache();
            }
            return ['previous'];
        }
        return ['current'];
    });
    echo $result[0].PHP_EOL;
    exit(0);
}
if (in_array($argv[2], ['hold', 'crash'], true)) {
    $side = $argv[3];
    if ($argv[2] === 'crash' && $cache->begin($id) === null) { exit(1); }
    $lock = new ReflectionMethod($cache, 'locked');
    $result = $lock->invoke($cache, $id, static function () use ($directory, $side): bool {
        file_put_contents($directory.'/ready-'.$side, 'locked');
        $deadline = microtime(true) + 30;
        while (! is_file($directory.'/release-'.$side)) {
            if (microtime(true) >= $deadline) { return false; }
            usleep(50000);
            clearstatcache();
        }

        return true;
    });
    if ($result !== true) { exit(1); }
    echo 'released'.PHP_EOL;
    exit(0);
}
$result = match ($argv[2]) {
    'identity' => $id,
    'read' => $cache->generation($id) ?? 'blocked',
    'begin' => $cache->begin($id) ?? 'error',
    'finish' => $cache->finish($id, $argv[3] ?? '') ? 'ok' : 'error',
    'recover' => $cache->recoverOffline($id) ? 'ok' : 'error',
    'entry' => $cache->remember($id, 'entry', 60, fn () => [$argv[3]])[0],
    default => 'error',
};
echo $result.PHP_EOL;
'@
[IO.File]::WriteAllText($probe, $code, [Text.UTF8Encoding]::new($false))
$dockerProbe = "/app/storage/framework/testing/probe-$nonce.php"
$windowsConfig = @(& $aydraPhp $probe $nonce config)
if ($LASTEXITCODE -ne 0 -or $windowsConfig.Count -ne 1) { throw 'Configuration Herd illisible.' }
$dockerConfig = @(& docker exec $container php $dockerProbe $nonce config)
if ($LASTEXITCODE -ne 0 -or $dockerConfig.Count -ne 1 -or $windowsConfig[0] -cne $dockerConfig[0]) { throw 'Configuration cache ou base centrale différente entre Herd et Docker.' }
$windowsConfig[0] | ConvertFrom-Json
$windowsId = (& $aydraPhp $probe $nonce identity).Trim()
$dockerId = (& docker exec $container php $dockerProbe $nonce identity).Trim()
if ($windowsId -ne $dockerId) { throw 'Identites differentes.' }
$old = (& $aydraPhp $probe $nonce read).Trim()
$a = (& $aydraPhp $probe $nonce begin).Trim()
$b = (& docker exec $container php $dockerProbe $nonce begin).Trim()
if ((& $aydraPhp $probe $nonce read).Trim() -ne 'blocked') { throw 'Marqueur non visible.' }
if ((& $aydraPhp $probe $nonce finish $a).Trim() -ne 'ok') { throw 'Premier marqueur non termine.' }
if ((& docker exec $container php $dockerProbe $nonce read).Trim() -ne 'blocked') { throw 'Second marqueur perdu.' }
if ((& docker exec $container php $dockerProbe $nonce finish $b).Trim() -ne 'ok') { throw 'Second marqueur non termine.' }
$new = (& $aydraPhp $probe $nonce read).Trim()
if ($new -eq $old -or $new -ne (& docker exec $container php $dockerProbe $nonce read).Trim()) { throw 'Generation incoherente.' }
$dir = Join-Path (Split-Path $probe) "probe-data-$nonce"
function Wait-ProbeFile([string]$Path) {
    $end = (Get-Date).AddSeconds(20)
    while ((Get-Date) -lt $end) {
        if ((Test-Path -LiteralPath $Path) -and (Get-Item -LiteralPath $Path).Length -gt 0) { return }
        Start-Sleep -Milliseconds 100
    }
    throw "Signal de sonde absent : $Path"
}
$holder = Start-Process -FilePath $aydraPhp -ArgumentList @(('"{0}"' -f $probe), $nonce, 'hold', 'windows') -PassThru -WindowStyle Hidden
$null = $holder.Handle
try {
    Wait-ProbeFile (Join-Path $dir 'ready-windows')
    if ((& docker exec $container php $dockerProbe $nonce read).Trim() -ne 'blocked') { throw 'Windows ne bloque pas Docker.' }
} finally {
    New-Item -ItemType File -Path (Join-Path $dir 'release-windows') -Force | Out-Null
    $holder.WaitForExit()
}
if ($holder.ExitCode -ne 0) { throw 'Le processus Windows n''a pas libéré le verrou.' }

$dockerJob = Start-Job -ArgumentList $container,$dockerProbe,$nonce -ScriptBlock {
    param($container, $probe, $nonce)
    & docker exec $container php $probe $nonce hold docker
    if ($LASTEXITCODE -ne 0) { throw 'Le processus Docker n''a pas libéré le verrou.' }
}
try {
    Wait-ProbeFile (Join-Path $dir 'ready-docker')
    if ((& $aydraPhp $probe $nonce read).Trim() -ne 'blocked') { throw 'Docker ne bloque pas Windows.' }
} finally {
    New-Item -ItemType File -Path (Join-Path $dir 'release-docker') -Force | Out-Null
    Wait-Job $dockerJob -Timeout 35 | Out-Null
}
if ($dockerJob.State -ne 'Completed' -or (Receive-Job $dockerJob -ErrorAction Stop) -ne 'released') { throw 'Verrou Docker non libéré.' }
Remove-Job $dockerJob

if ((& $aydraPhp $probe $nonce entry previous).Trim() -ne 'previous') { throw 'Entrée de départ absente.' }
$writer = Start-Process -FilePath $aydraPhp -ArgumentList @(('"{0}"' -f $probe), $nonce, 'crash', 'crash') -PassThru -WindowStyle Hidden
try {
    Wait-ProbeFile (Join-Path $dir 'ready-crash')
    if ((& docker exec $container php $dockerProbe $nonce read).Trim() -ne 'blocked') { throw 'Le verrou du processus à arrêter n''est pas visible.' }
} finally {
    if (-not $writer.HasExited) { $writer.Kill() }
    $writer.WaitForExit()
}
if (-not (Test-Path -LiteralPath (Join-Path $dir "$windowsId.lock.mutex") -PathType Container)) { throw 'Le processus n''a pas été interrompu sous verrou.' }
if ((& docker exec $container php $dockerProbe $nonce entry database).Trim() -ne 'database') { throw 'Repli après interruption absent.' }
# Les seuls processus de la sonde utilisant ce périmètre sont arrêtés.
if ((& docker exec $container php $dockerProbe $nonce recover).Trim() -ne 'ok') { throw 'Récupération impossible.' }
$recovered = (& $aydraPhp $probe $nonce read).Trim()
if ($recovered -notmatch '^[a-f0-9]{32}$' -or $recovered -eq $new -or (Test-Path -LiteralPath (Join-Path $dir "$windowsId.lock.mutex"))) { throw 'Génération récupérée invalide.' }
if ((& docker exec $container php $dockerProbe $nonce entry rebuilt).Trim() -ne 'rebuilt' -or (& $aydraPhp $probe $nonce entry unexpected).Trim() -ne 'rebuilt') { throw 'Reconstruction incohérente ou ancienne génération réutilisée.' }

$raceLog = Join-Path $dir 'rebuild.log'
$reader = Start-Process -FilePath $aydraPhp -ArgumentList @(('"{0}"' -f $probe), $nonce, 'rebuild') -RedirectStandardOutput $raceLog -PassThru -WindowStyle Hidden
$null = $reader.Handle
$ready = Join-Path $dir 'rebuild-ready'
$end = (Get-Date).AddSeconds(20)
while (-not (Test-Path -LiteralPath $ready) -and (Get-Date) -lt $end) { Start-Sleep -Milliseconds 100 }
if (-not (Test-Path -LiteralPath $ready)) { throw 'Lecture de reconstruction absente.' }
$token = (& docker exec $container php $dockerProbe $nonce begin).Trim()
if ((& docker exec $container php $dockerProbe $nonce finish $token).Trim() -ne 'ok') { throw 'Invalidation Docker impossible.' }
New-Item -ItemType File -Path (Join-Path $dir 'rebuild-resume') | Out-Null
$reader.WaitForExit()
if ($reader.ExitCode -ne 0 -or (Get-Content -Raw -LiteralPath $raceLog).Trim() -ne 'current') { throw 'Une ancienne reconstruction a ete servie.' }
Write-Output 'PASS : stockage partage, verrou, interruption et reconstruction concurrente.'

```

Conserver la sortie pour la revue. Si un point échoue, garder `AYDRA_REFERENCE_CACHE_VALIDATED=false` et `AYDRA_REFERENCE_CACHE_DIRECT_READS=true` sur tous les processus.

## Récupération administrative

1. Mettre le site en maintenance et arrêter réellement Herd, les workers Docker, le planificateur et toute commande ou intégration susceptible de lire ou d’écrire dans ce namespace. Attendre la fin des requêtes et transactions en cours des deux côtés. Si l’arrêt ne peut pas être vérifié, garder le cache désactivé et planifier une rotation.
2. Dans le contexte CLI Herd, conserver l’ancien `AYDRA_REFERENCE_CACHE_DEPLOYMENT` et vérifier que `validated=false` et `direct_reads=true` sont effectivement chargés. Repérer l’empreinte de 64 caractères dans le nom du fichier `.lock` ou du dossier `.lock.mutex` du périmètre concerné. Lancer une seule récupération à la fois. `--offline` atteste l’arrêt vérifié à l’étape 1.

   ```powershell
   $aydraPhp = 'C:\Users\habou\.config\herd\bin\php85\php.exe'
   & $aydraPhp artisan config:show central.reference_cache --no-interaction
   & $aydraPhp artisan aydra:recover-reference-cache '<EMPREINTE_DU_PERIMETRE>' --offline --no-interaction
   ```

3. La récupération publie une nouvelle génération avant de libérer le verrou abandonné. En cas d’erreur, maintenir le repli MySQL. Si des écritures ont eu lieu pendant que les invalidations étaient désactivées, ou en cas de doute, définir un **nouvel identifiant de déploiement** inédit et identique côté Herd et Docker avant toute réactivation. Une génération réparée sur un périmètre ne valide pas les autres. Redémarrer tous les processus ensemble avec la même configuration effective, refaire la sonde, puis activer le cache uniquement après validation. Ne jamais reprendre un namespace qui a pu manquer des invalidations.
