<?php

declare(strict_types=1);

namespace CrazyGoat\FoundationDB\Tests\Integration;

use CrazyGoat\FoundationDB\BlobGranuleLoader;
use CrazyGoat\FoundationDB\Database;
use CrazyGoat\FoundationDB\FDBException;
use CrazyGoat\FoundationDB\KeyRange;
use CrazyGoat\FoundationDB\RangeOptions;
use CrazyGoat\FoundationDB\Tenant;
use CrazyGoat\FoundationDB\Transaction;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class BlobGranuleTest extends TestCase
{
    use DatabaseCleanupTrait {
        setUp as private traitSetUp;
        tearDown as private cleanupDatabase;
    }

    /**
     * Ranges this test blobbified, with the cleanup to run in tearDown().
     *
     * @var list<\Closure(): void>
     */
    private array $blobRangeCleanups = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->getDatabase();
        // Recover from an interrupted previous run (Ctrl-C, killed PHPUnit)
        // before anything else: leftover blob-range keys throttle normal
        // transactions to 0, so the system-immediate clear (and its empty
        // check) must run before the trait's normal-priority clearAll().
        $this->clearBlobRangeMetadata();
        $this->assertBlobRangeMetadataEmpty();
        // The trait setUp() clears all normal data before each test; the
        // class override would shadow it without this alias call.
        $this->traitSetUp();
        $this->enableBlobGranules();
    }

    protected function tearDown(): void
    {
        // Unblobbify even when a test skips or fails: a range left behind on a
        // cluster without blob workers makes ratekeeper set the transaction
        // limits to 0 and degrades the whole stack.
        $metadataEmpty = false;
        try {
            foreach (array_reverse($this->blobRangeCleanups) as $cleanup) {
                try {
                    $cleanup();
                } catch (\Throwable $e) {
                    // Cleanup failures must stay visible without hiding the test
                    // result of the test that just ran.
                    fwrite(STDERR, 'BlobGranuleTest cleanup failed: ' . $e->getMessage() . "\n");
                }
            }
            $this->blobRangeCleanups = [];
            $this->clearBlobRangeMetadata();
            $this->assertBlobRangeMetadataEmpty();
            $metadataEmpty = true;
        } finally {
            // The empty-range assert above throws on a failed cleanup. A
            // normal-priority clearAll() would then hang on the throttled
            // cluster, so it runs only after a verified empty range.
            if ($metadataEmpty) {
                $this->cleanupDatabase();
            } else {
                fwrite(STDERR, "BlobGranuleTest: skipping normal clearAll after failed blob-range cleanup\n");
            }
            parent::tearDown();
        }
    }

    #[Test]
    public function blobbifyRangeAndListBlobbifiedRanges(): void
    {
        $db = $this->getDatabase();
        $this->writeSampleData($db, 'bg_blobbify', 50);

        $begin = 'bg_blobbify:';
        $end = 'bg_blobbify;';

        $this->blobbifyTrackedRange($db, $begin, $end);

        $ranges = $db->listBlobbifiedRanges($begin, $end);
        self::assertNotEmpty($ranges);
        foreach ($ranges as $range) {
            self::assertInstanceOf(KeyRange::class, $range);
            self::assertGreaterThanOrEqual($begin, $range->begin);
            self::assertLessThanOrEqual($end, $range->end);
        }

        self::assertTrue($db->verifyBlobRange($begin, $end));

        // Deliberate duplicate write: this call verifies unblobbifyRange()
        // itself; the tracked cleanup registered above repeats it in tearDown().
        $db->unblobbifyRange($begin, $end);
        self::assertEmpty($db->listBlobbifiedRanges($begin, $end));
    }

    #[Test]
    public function getBlobGranuleRangesListsGranuleBoundaries(): void
    {
        $db = $this->getDatabase();
        $this->writeSampleData($db, 'bg_ranges', 50);

        $begin = 'bg_ranges:';
        $end = 'bg_ranges;';

        $this->blobbifyTrackedRange($db, $begin, $end);

        $tr = $db->createTransaction();
        try {
            $ranges = $tr->getBlobGranuleRanges($begin, $end)->await();
        } finally {
            $tr->reset();
        }

        // Granule boundaries depend on cluster state; on a fresh cluster the
        // whole keyspace is a single granule, so the list may legitimately
        // be empty. What we can always assert is that the result is stable
        // and every returned boundary is inside the requested range.
        $tr2 = $db->createTransaction();
        try {
            $ranges2 = $tr2->getBlobGranuleRanges($begin, $end)->await();
        } finally {
            $tr2->reset();
        }
        self::assertCount(count($ranges), $ranges2);

        foreach ($ranges as $range) {
            self::assertInstanceOf(KeyRange::class, $range);
            self::assertGreaterThanOrEqual($begin, $range->begin);
            self::assertLessThanOrEqual($end, $range->end);
        }
    }

    #[Test]
    public function flushBlobRangeCompactsAndKeepsRangeVerified(): void
    {
        $db = $this->getDatabase();
        $this->writeSampleData($db, 'bg_flush', 50);

        $begin = 'bg_flush:';
        $end = 'bg_flush;';

        $this->blobbifyTrackedRange($db, $begin, $end);
        $db->flushBlobRange($begin, $end, true);

        self::assertTrue($db->verifyBlobRange($begin, $end));
    }

    #[Test]
    public function purgeBlobGranulesCompletes(): void
    {
        $db = $this->getDatabase();
        $this->writeSampleData($db, 'bg_purge', 50);

        $begin = 'bg_purge:';
        $end = 'bg_purge;';

        $this->blobbifyTrackedRange($db, $begin, $end);
        $db->purgeBlobGranules($begin, $end);
        $db->waitPurgeGranulesComplete($end);

        self::assertTrue($db->verifyBlobRange($begin, $end));
    }

    #[Test]
    public function tenantBlobGranuleLifecycle(): void
    {
        $name = 'test_bg_tenant';
        $begin = 'bg_tenant:';
        $end = 'bg_tenant;';
        $tenant = null;
        $tenantBlobbified = false;
        $this->createTenantViaFdbcli($name);

        try {
            $db = $this->getDatabase();
            $tenant = $db->openTenant($name);
            $tr = $tenant->createTransaction();
            for ($i = 0; $i < 50; $i++) {
                $tr->set('bg_tenant:' . $i, 'value-' . $i);
            }
            $tr->commit()->await();
            $tr->reset();

            $tenant->blobbifyRange($begin, $end);
            $tenantBlobbified = true;

            $ranges = $tenant->listBlobbifiedRanges($begin, $end);
            self::assertNotEmpty($ranges);

            self::assertTrue($tenant->verifyBlobRange($begin, $end));

            $tenant->flushBlobRange($begin, $end);
            $tenant->purgeBlobGranules($begin, $end);
            $tenant->waitPurgeGranulesComplete($end);
        } finally {
            if ($tenantBlobbified && $tenant instanceof Tenant) {
                try {
                    $tenant->unblobbifyRange($begin, $end);
                } catch (\Throwable $e) {
                    // Tenant cleanup must not hide the test result, but the
                    // failure must stay visible.
                    fwrite(STDERR, 'BlobGranuleTest tenant cleanup failed: ' . $e->getMessage() . "\n");
                }
            }
            $this->deleteTenantViaFdbcli($name);
        }
    }

    #[Test]
    public function readBlobGranulesRequiresLoader(): void
    {
        $db = $this->getDatabase();
        $this->writeSampleData($db, 'bg_read', 20);
        $this->blobbifyTrackedRange($db, 'bg_read:', 'bg_read;');

        $tr = $db->createTransaction();
        try {
            $this->expectException(\InvalidArgumentException::class);
            $tr->readBlobGranules('bg_read:', 'bg_read;', 0);
        } finally {
            $tr->reset();
        }
    }

    #[Test]
    public function readBlobGranulesIssuesRequest(): void
    {
        $db = $this->getDatabase();
        $this->writeSampleData($db, 'bg_read_req', 20);
        // The worker must exist before the blocking call; without one it
        // would never complete instead of skipping.
        $this->waitForBlobWorkers();
        $this->blobbifyTrackedRangeBlocking($db, 'bg_read_req:', 'bg_read_req;');

        $tr = $db->createTransaction();
        try {
            $loader = new class implements BlobGranuleLoader {
                /** @var array<int, array{string, int, int}> */
                private array $loads = [];

                public int $loadsCalled = 0;

                private int $nextLoadId = 0;

                public function startLoad(string $filename, int $offset, int $length, int $fullFileLength): int
                {
                    $loadId = ++$this->nextLoadId;
                    $this->loads[$loadId] = [$filename, $offset, $length];
                    $this->loadsCalled++;

                    return $loadId;
                }

                public function getLoad(int $loadId): string
                {
                    if (!isset($this->loads[$loadId])) {
                        throw new \RuntimeException('Unknown blob granule load id ' . $loadId);
                    }
                    [$filename, $offset, $length] = $this->loads[$loadId];
                    if (str_contains($filename, '..') || str_contains($filename, '://')) {
                        throw new \RuntimeException('Unsafe granule filename for load ' . $loadId . ': ' . $filename);
                    }
                    $root = getenv('FDB_BLOBS_DIR') ?: '/var/fdb/blobs';
                    $path = rtrim($root, '/') . '/' . ltrim($filename, '/');
                    $data = file_get_contents($path, false, null, max(0, $offset), max(0, $length));
                    if ($data === false || strlen($data) !== max(0, $length)) {
                        throw new \RuntimeException('Failed to read granule bytes for load ' . $loadId . ' from ' . $path);
                    }

                    return $data;
                }

                public function freeLoad(int $loadId): void
                {
                    unset($this->loads[$loadId]);
                }
            };

            $kvs = $tr->readBlobGranules('bg_read_req:', 'bg_read_req;', 0, $loader, null, false);
            self::assertNotEmpty($kvs);
            self::assertGreaterThan(0, $loader->loadsCalled, 'the loader must serve granule bytes');
        } catch (FDBException $e) {
            // The default test cluster has no blob store, so the C API
            // reports "Operation is not supported" for granule reads.
            self::assertContains($e->fdbCode, [1064, 2018, 2108]);
            self::markTestSkipped('Cluster has no granule blob store: ' . $e->getMessage());
        } finally {
            $tr->reset();
        }
    }

    #[Test]
    public function summarizeBlobGranulesReturnsSummaries(): void
    {
        $db = $this->getDatabase();
        $this->writeSampleData($db, 'bg_summary', 20);
        $this->waitForBlobWorkers();
        $this->blobbifyTrackedRangeBlocking($db, 'bg_summary:', 'bg_summary;');

        $tr = $db->createTransaction();
        try {
            $summaries = $tr->summarizeBlobGranules('bg_summary:', 'bg_summary;')->await();
            self::assertNotEmpty($summaries);
            foreach ($summaries as $summary) {
                self::assertGreaterThanOrEqual('bg_summary:', $summary->keyRange->begin);
                self::assertLessThanOrEqual('bg_summary;', $summary->keyRange->end);
            }
        } catch (FDBException $e) {
            // No granule history on a cluster without a blob store.
            self::assertContains($e->fdbCode, [1064, 2018]);
            self::markTestSkipped('Cluster has no granule history: ' . $e->getMessage());
        } finally {
            $tr->reset();
        }
    }

    #[Test]
    public function summarizeBlobGranulesRejectsZeroRangeLimit(): void
    {
        $db = $this->getDatabase();
        $this->writeSampleData($db, 'bg_summary_limit', 10);

        $tr = $db->createTransaction();
        try {
            $this->expectException(\InvalidArgumentException::class);
            $tr->summarizeBlobGranules('bg_summary_limit:', 'bg_summary_limit;', null, 0);
        } finally {
            $tr->reset();
        }
    }

    private function blobbifyTrackedRange(Database $db, string $begin, string $end): void
    {
        $db->blobbifyRange($begin, $end);
        $this->blobRangeCleanups[] = static function () use ($db, $begin, $end): void {
            $db->unblobbifyRange($begin, $end);
        };
    }

    /**
     * Blocking variant for tests that assert on materialized granule data:
     * returns only after the range is durably committed by a worker.
     */
    private function blobbifyTrackedRangeBlocking(Database $db, string $begin, string $end): void
    {
        // Register the cleanup first, so a failure inside the blocking
        // call still leaves the range tracked for tearDown.
        $this->blobRangeCleanups[] = static function () use ($db, $begin, $end): void {
            $db->unblobbifyRange($begin, $end);
        };
        $db->blobbifyRangeBlocking($begin, $end);
    }

    /**
     * Remove the inactive blob-range keys left by unblobbifyRange().
     *
     * unblobbifyRange() sets the range value to inactive but keeps the key in
     * the system keyspace. Ratekeeper's checkAnyBlobRanges() counts any key in
     * that range, so a cluster with no blob workers still throttles all
     * transactions to 0 until the keys are gone.
     */
    private function clearBlobRangeMetadata(): void
    {
        try {
            $this->getDatabase()->transact(static function (Transaction $tr): void {
                $tr->options()->setAccessSystemKeys()->setPrioritySystemImmediate();
                $tr->clearRange("\xff\x02/blobRange/", "\xff\x02/blobRange0");
            });
        } catch (\Throwable $e) {
            fwrite(STDERR, 'BlobGranuleTest blob-range clear failed: ' . $e->getMessage() . "\n");
        }
    }

    /**
     * Wait until the blob manager has recruited a worker (the compose
     * stack runs one fdb-blob-worker process). Skip when none appears, so
     * smaller custom clusters without blob workers keep working.
     */
    private function waitForBlobWorkers(): void
    {
        $clusterFile = getenv('FDB_CLUSTER_FILE') ?: '/etc/foundationdb/fdb.cluster';
        $deadline = microtime(true) + 60;
        do {
            $output = shell_exec(sprintf(
                "timeout 5 fdbcli -C %s --exec 'status json' 2>/dev/null",
                escapeshellarg($clusterFile),
            ));
            if (is_string($output) && preg_match('/"blob_worker_missing"\s*:\s*false/', $output) === 1) {
                return;
            }
            sleep(2);
        } while (microtime(true) < $deadline);
        self::markTestSkipped('No blob worker recruited within 60s (status json still reports blob_worker_missing)');
    }

    private function assertBlobRangeMetadataEmpty(): void
    {
        $remaining = $this->getDatabase()->transact(static function (Transaction $tr): int {
            // System-immediate priority like the clear: with the default
            // priority a throttled cluster would stall this read forever
            // exactly when keys remain. The limit keeps it a presence check.
            $tr->options()->setAccessSystemKeys()->setPrioritySystemImmediate();
            $range = $tr->getRange("\xff\x02/blobRange/", "\xff\x02/blobRange0", new RangeOptions(limit: 1));

            $count = 0;
            foreach ($range as $rangeKey) {
                ++$count;
            }

            return $count;
        });
        self::assertSame(0, $remaining, 'blob-range metadata must be empty after cleanup');
    }

    private function writeSampleData(Database $db, string $prefix, int $count): void
    {
        $db->transact(function ($tr) use ($prefix, $count): void {
            for ($i = 0; $i < $count; $i++) {
                $tr->set($prefix . ':' . $i, 'value-' . $i);
            }
        });
    }

    private function enableBlobGranules(): void
    {
        $clusterFile = getenv('FDB_CLUSTER_FILE') ?: '/etc/foundationdb/fdb.cluster';
        $output = (string) shell_exec(
            sprintf("fdbcli -C %s --exec 'configure blob_granules_enabled=1' 2>&1", escapeshellarg($clusterFile)),
        );
        if (
            !str_contains($output, 'committed')
            && !str_contains($output, 'already')
            && !str_contains($output, 'Configuration changed')
        ) {
            self::markTestSkipped('Could not enable blob granules: ' . $output);
        }
    }

    private function createTenantViaFdbcli(string $name): void
    {
        $this->configureTenantMode();
        $clusterFile = getenv('FDB_CLUSTER_FILE') ?: '/etc/foundationdb/fdb.cluster';
        $output = (string) shell_exec(
            sprintf("fdbcli -C %s --exec 'createtenant %s' 2>&1", escapeshellarg($clusterFile), escapeshellarg($name)),
        );
        if (!str_contains($output, 'created') && !str_contains($output, 'already exists')) {
            self::markTestSkipped('Could not create tenant: ' . $output);
        }
    }

    private function configureTenantMode(): void
    {
        $clusterFile = getenv('FDB_CLUSTER_FILE') ?: '/etc/foundationdb/fdb.cluster';
        $output = (string) shell_exec(
            sprintf("fdbcli -C %s --exec 'configure tenant_mode=optional_experimental' 2>&1", escapeshellarg($clusterFile)),
        );
        if (
            !str_contains($output, 'committed')
            && !str_contains($output, 'already')
            && !str_contains($output, 'Configuration changed')
        ) {
            self::markTestSkipped('Could not configure tenant mode: ' . $output);
        }
    }

    private function deleteTenantViaFdbcli(string $name): void
    {
        $clusterFile = getenv('FDB_CLUSTER_FILE') ?: '/etc/foundationdb/fdb.cluster';
        $output = [];
        $exitCode = 0;
        exec(sprintf("fdbcli -C %s --exec 'deletetenant %s' 2>&1", escapeshellarg($clusterFile), escapeshellarg($name)), $output, $exitCode);
        if ($exitCode !== 0) {
            fwrite(STDERR, 'BlobGranuleTest tenant delete failed (exit ' . $exitCode . '): ' . implode("\n", $output) . "\n");
        }
    }
}
