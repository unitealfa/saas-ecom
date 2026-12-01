<?php

namespace Tests\Central\Unit;

use App\Services\ReferenceCacheGeneration;
use PHPUnit\Framework\TestCase;

final class ReferenceCacheGenerationTest extends TestCase
{
    private string $directory;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir().DIRECTORY_SEPARATOR.'aydra-reference-test-'.bin2hex(random_bytes(12));
        mkdir($this->directory, 0700);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->directory.DIRECTORY_SEPARATOR.'*') ?: [] as $path) {
            if (is_dir($path)) {
                rmdir($path);
            } else {
                unlink($path);
            }
        }
        rmdir($this->directory);
    }

    public function test_identity_is_explicit_and_isolates_deployments_and_tenants(): void
    {
        self::assertNull(ReferenceCacheGeneration::identity(null, 'base', 'catalog', 1));
        $first = ReferenceCacheGeneration::identity('deployment-a', 'base', 'catalog', 1, 'tenant-a');
        self::assertSame($first, ReferenceCacheGeneration::identity('deployment-a', 'base', 'catalog', 1, 'tenant-a'));
        self::assertNotSame($first, ReferenceCacheGeneration::identity('deployment-b', 'base', 'catalog', 1, 'tenant-a'));
        self::assertNotSame($first, ReferenceCacheGeneration::identity('deployment-a', 'base', 'catalog', 1, 'tenant-b'));
        self::assertNotSame($first, ReferenceCacheGeneration::identity('deployment-a', 'other', 'catalog', 1, 'tenant-a'));
    }

    public function test_writers_block_reads_until_all_are_finished_and_generation_changes(): void
    {
        $cache = new ReferenceCacheGeneration($this->directory);
        $id = ReferenceCacheGeneration::identity('deployment', 'base', 'catalog', 1);
        $first = $cache->generation($id);
        $a = $cache->begin($id);
        $b = $cache->begin($id);
        self::assertNotNull($first);
        self::assertNotSame($a, $b);
        self::assertNull($cache->generation($id));
        self::assertTrue($cache->finish($id, $a));
        self::assertNull($cache->generation($id));
        self::assertTrue($cache->finish($id, $b));
        self::assertNotSame($first, $cache->generation($id));
        self::assertFalse($cache->finish($id, $a));
    }

    public function test_corrupt_metadata_and_interrupted_writer_force_database_fallback(): void
    {
        $cache = new ReferenceCacheGeneration($this->directory);
        $id = ReferenceCacheGeneration::identity('deployment', 'base', 'catalog', 1);
        self::assertNotNull($cache->begin($id));
        self::assertNull((new ReferenceCacheGeneration($this->directory))->generation($id));
        file_put_contents($this->directory.DIRECTORY_SEPARATOR.$id.'.json', '{');
        self::assertNull($cache->generation($id));
        self::assertNull($cache->begin($id));
    }

    public function test_lost_metadata_does_not_erase_an_interrupted_writer(): void
    {
        $cache = new ReferenceCacheGeneration($this->directory);
        $id = ReferenceCacheGeneration::identity('deployment', 'base', 'catalog', 1);
        self::assertNotNull($cache->begin($id));
        unlink($this->directory.DIRECTORY_SEPARATOR.$id.'.json');
        self::assertNull($cache->generation($id));
        self::assertNull($cache->begin($id));
    }

    public function test_offline_recovery_replaces_abandoned_writer_and_mutex_before_rebuilding(): void
    {
        $cache = new ReferenceCacheGeneration($this->directory);
        $id = ReferenceCacheGeneration::identity('deployment', 'base', 'catalog', 1);
        $cache->remember($id, 'entry', 60, fn () => ['previous']);
        $previous = $cache->generation($id);
        $writer = $cache->begin($id);
        $mutex = $this->directory.'/'.$id.'.lock.mutex';
        self::assertTrue(mkdir($mutex));
        touch($mutex, 1);

        self::assertSame(['database'], $cache->remember($id, 'entry', 60, fn () => ['database']));
        self::assertSame(0, $cache->prune(false));
        self::assertDirectoryExists($mutex);
        self::assertTrue($cache->recoverOffline($id));
        self::assertDirectoryDoesNotExist($mutex);
        $current = $cache->generation($id);
        self::assertNotNull($current);
        self::assertNotSame($previous, $current);
        self::assertFalse($cache->finish($id, $writer));
        self::assertSame(['fresh'], $cache->remember($id, 'entry', 60, fn () => ['fresh']));
        self::assertSame(['fresh'], $cache->remember($id, 'entry', 60, fn () => ['unexpected']));
    }

    public function test_prune_leaves_temporary_files_until_their_scope_is_idle(): void
    {
        $cache = new ReferenceCacheGeneration($this->directory);
        $id = ReferenceCacheGeneration::identity('deployment', 'base', 'catalog', 1);
        $generation = $cache->generation($id);
        $entry = $this->directory.'/'.$id.'.'.$generation.'.'.hash('sha256', 'entry').'.entry';
        $metadata = $this->directory.'/'.$id.'.json';
        $cache->remember($id, 'entry', 60, fn () => ['fresh']);
        $suffix = '.'.str_repeat('a', 32).'.tmp';
        $other = $this->directory.'/unrelated.tmp';
        foreach ([$entry.$suffix, $metadata.$suffix, $other] as $file) {
            file_put_contents($file, 'temporary');
        }
        $mutex = $this->directory.'/'.$id.'.lock.mutex';
        self::assertTrue(mkdir($mutex));
        self::assertSame(0, $cache->prune(false));
        rmdir($mutex);
        $writer = $cache->begin($id);
        self::assertSame(0, $cache->prune(false));
        self::assertFileExists($metadata.$suffix);
        self::assertFileExists($entry.$suffix);
        self::assertTrue($cache->recoverOffline($id));
        self::assertFalse($cache->finish($id, $writer));

        self::assertSame(3, $cache->prune(true));
        self::assertFileExists($metadata.$suffix);
        self::assertSame(3, $cache->prune(false));
        self::assertFileDoesNotExist($metadata.$suffix);
        self::assertFileDoesNotExist($entry.$suffix);
        self::assertFileExists($other);
        self::assertFileExists($metadata);
        self::assertFileExists($this->directory.'/'.$id.'.lock');
    }

    public function test_warm_entries_fall_back_when_a_writer_is_abandoned_or_metadata_is_corrupt(): void
    {
        $cache = new ReferenceCacheGeneration($this->directory);
        $id = ReferenceCacheGeneration::identity('deployment', 'base', 'catalog', 1);
        self::assertSame(['cached'], $cache->remember($id, 'entry', 60, fn () => ['cached']));
        self::assertSame(['cached'], $cache->remember($id, 'entry', 60, fn () => ['unexpected']));

        self::assertNotNull($cache->begin($id));
        self::assertSame(['from database'], $cache->remember($id, 'entry', 60, fn () => ['from database']));
        file_put_contents($this->directory.'/'.$id.'.json', '{');
        self::assertSame(['fresh data'], $cache->remember($id, 'entry', 60, fn () => ['fresh data']));
    }

    public function test_rebuild_cannot_publish_a_superseded_generation_and_cleanup_is_targeted(): void
    {
        $cache = new ReferenceCacheGeneration($this->directory);
        $id = ReferenceCacheGeneration::identity('deployment', 'base', 'catalog', 1);
        $cache->remember($id, 'old', 60, fn () => ['old']);
        $reads = 0;
        $result = $cache->remember($id, 'race', 60, function () use ($id, $cache, &$reads): array {
            if (++$reads === 1) {
                $token = $cache->begin($id);
                self::assertTrue($cache->finish($id, $token));

                return ['old'];
            }

            return ['new'];
        });

        self::assertSame(['new'], $result);
        $cache->remember($id, 'expired', -1, fn () => ['expired']);
        $cache->remember($id, 'fresh', 60, fn () => ['fresh']);
        file_put_contents($this->directory.'/unrelated.entry', 'keep');
        self::assertSame(2, $cache->prune(true));
        self::assertSame(2, $cache->prune(false));
        self::assertSame(0, $cache->prune(false));
        self::assertFileExists($this->directory.'/unrelated.entry');
        self::assertSame(['fresh'], $cache->remember($id, 'fresh', 60, fn () => ['unexpected']));
    }
}
