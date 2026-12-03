<?php

namespace Tests\Central\Unit;

use App\Services\ReferenceCacheGeneration;
use PHPUnit\Framework\TestCase;

final class ReferenceCacheConcurrencyTest extends TestCase
{
    public function test_process_interruption_leaves_the_acquired_mutex_until_offline_recovery(): void
    {
        $directory = sys_get_temp_dir().DIRECTORY_SEPARATOR.'aydra-reference-crash-'.bin2hex(random_bytes(12));
        $cache = new ReferenceCacheGeneration($directory);
        $id = ReferenceCacheGeneration::identity('deployment', 'base', 'catalog', 1);
        $cache->remember($id, 'entry', 60, fn () => ['previous']);
        $previous = $cache->generation($id);
        $code = <<<'PHP'
            require $argv[1];
            $cache = new App\Services\ReferenceCacheGeneration($argv[2]);
            $lock = new ReflectionMethod($cache, 'locked');
            $lock->invoke($cache, $argv[3], function (): void {
                echo "locked\n";
                fflush(STDOUT);
                sleep(30);
            });
            PHP;
        $process = proc_open([PHP_BINARY, '-r', $code, realpath(__DIR__.'/../../../vendor/autoload.php'), $directory, $id], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        try {
            self::assertIsResource($process);
            stream_set_blocking($pipes[1], false);
            $deadline = microtime(true) + 5;
            do {
                $signal = fgets($pipes[1]);
                if ($signal !== false) {
                    break;
                }
                usleep(10000);
            } while (microtime(true) < $deadline);
            self::assertSame('locked', trim((string) $signal));
            self::assertNull($cache->generation($id));
            self::assertTrue(proc_terminate($process, 9));
            fclose($pipes[1]);
            fclose($pipes[2]);
            proc_close($process);
            self::assertDirectoryExists($directory.'/'.$id.'.lock.mutex');
            self::assertSame(['database'], $cache->remember($id, 'entry', 60, fn () => ['database']));
            self::assertTrue($cache->recoverOffline($id));
            self::assertNotSame($previous, $cache->generation($id));
            self::assertSame(['new'], $cache->remember($id, 'entry', 60, fn () => ['new']));
        } finally {
            if (is_resource($process)) {
                proc_terminate($process, 9);
                fclose($pipes[1]);
                fclose($pipes[2]);
                proc_close($process);
            }
            foreach (glob($directory.'/*') ?: [] as $path) {
                is_dir($path) ? rmdir($path) : unlink($path);
            }
            rmdir($directory);
        }
    }

    public function test_concurrent_writers_do_not_remove_each_others_markers(): void
    {
        $directory = sys_get_temp_dir().DIRECTORY_SEPARATOR.'aydra-reference-concurrent-'.bin2hex(random_bytes(12));
        mkdir($directory, 0700);
        $cache = new ReferenceCacheGeneration($directory);
        $identity = ReferenceCacheGeneration::identity('deployment', 'base', 'catalog', 1);
        $old = $cache->generation($identity);
        $processes = [];
        try {
            for ($i = 0; $i < 4; $i++) {
                $code = 'require $argv[1]; $c = new App\\Services\\ReferenceCacheGeneration($argv[2]); echo $c->begin($argv[3]);';
                $process = proc_open([PHP_BINARY, '-r', $code, realpath(__DIR__.'/../../../vendor/autoload.php'), $directory, $identity], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
                self::assertIsResource($process);
                $processes[] = [$process, $pipes];
            }
            $tokens = [];
            foreach ($processes as [$process, $pipes]) {
                $tokens[] = stream_get_contents($pipes[1]);
                $error = stream_get_contents($pipes[2]);
                fclose($pipes[1]);
                fclose($pipes[2]);
                self::assertSame(0, proc_close($process), $error);
            }
            self::assertCount(4, array_unique($tokens));
            self::assertNull($cache->generation($identity));
            foreach ($tokens as $index => $token) {
                self::assertTrue($cache->finish($identity, $token));
                if ($index < 3) {
                    self::assertNull($cache->generation($identity));
                }
            }
            self::assertNotSame($old, $cache->generation($identity));
        } finally {
            foreach (glob($directory.DIRECTORY_SEPARATOR.'*') ?: [] as $path) {
                unlink($path);
            }
            rmdir($directory);
        }
    }
}
