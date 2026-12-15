<?php

declare(strict_types=1);

namespace CrazyGoat\FoundationDB\Tests\Integration;

use CrazyGoat\FoundationDB\Database;
use CrazyGoat\FoundationDB\FoundationDB;

trait DatabaseCleanupTrait
{
    private static bool $dbInitialized = false;

    private static Database $database;

    protected function getDatabase(): Database
    {
        if (!self::$dbInitialized) {
            FoundationDB::reset();
            FoundationDB::apiVersion(730);
            self::$database = FoundationDB::open();
            self::$dbInitialized = true;
        }

        return self::$database;
    }

    protected function setUp(): void
    {
        $db = $this->getDatabase();

        // Bound the cleanup (#178): a recovering cluster must fail this
        // test fast with a clear message instead of blocking clearAll()
        // (and the whole suite) in the unbounded transact retry loop.
        $this->waitForClusterAvailable($db);
        $this->clearAllBounded($db);
    }

    /**
     * Poll cluster availability with 1-second transaction timeouts.
     *
     * A healthy cluster answers on the first probe, so the normal path
     * stays fast; the wait only engages while a worker is restarting.
     */
    private function waitForClusterAvailable(Database $db): void
    {
        $deadline = microtime(true) + 30;
        do {
            try {
                $tr = $db->createTransaction();
                $tr->options()->setTimeout(1000);
                $tr->get("\xff\xff/status/json")->await();

                return;
            } catch (\Throwable) {
                usleep(1_000_000);
            }
        } while (microtime(true) < $deadline);

        self::fail('Cluster unavailable after 30s bounded wait; refusing to block in clearAll()');
    }

    /**
     * Clear the keyspace with a per-transaction timeout and one retry,
     * outside the unbounded transact() retry loop.
     */
    private function clearAllBounded(Database $db): void
    {
        $lastMessage = 'unknown error';
        for ($attempt = 0; $attempt < 2; $attempt++) {
            try {
                $tr = $db->createTransaction();
                $tr->options()->setTimeout(5000);
                $tr->clearRange('', "\xFF");
                $tr->commit()->await();

                return;
            } catch (\Throwable $e) {
                $lastMessage = $e->getMessage();
                sleep(1);
            }
        }

        self::fail('clearAll failed after 2 bounded attempts: ' . $lastMessage);
    }

    protected function tearDown(): void
    {
        // Optional: clear after test as well to ensure clean state
        // This helps if test fails in the middle
        try {
            $this->getDatabase()->clearAll();
        } catch (\Exception) {
            // Ignore cleanup errors in tearDown
        }
    }
}
