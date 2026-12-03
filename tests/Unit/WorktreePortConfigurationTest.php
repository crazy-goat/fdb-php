<?php

declare(strict_types=1);

namespace CrazyGoat\FoundationDB\Tests\Unit;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class WorktreePortConfigurationTest extends TestCase
{
    #[Test]
    public function worktreeSetupCreatesOverridesForAllComposeHostPorts(): void
    {
        $script = self::repoFile('bin/worktree.sh');

        self::assertStringContainsString("grep -rhoE '\\\$\\{[A-Z0-9_]*PORT[A-Z0-9_]*:-[0-9]+\\}'", $script);
        self::assertStringContainsString('export COMPOSE_PROJECT_NAME="$project" COMPOSE_ENV_FILES="$PWD/.env.worktree"', $script);
    }

    #[Test]
    public function teardownLoadsBaseAndWorktreeEnvironmentAndFailsClosed(): void
    {
        $clusterScript = self::repoFile('bin/host-cluster-file.sh');
        $teardown = self::repoFile('bin/worktree-teardown.sh');

        self::assertStringContainsString('[ -f .env ] && . ./.env', $clusterScript);
        self::assertStringContainsString('[ -f .env.worktree ] && . ./.env.worktree', $clusterScript);
        self::assertStringContainsString('docker compose config >/dev/null', $teardown);
        self::assertStringContainsString('docker compose down -v --remove-orphans', $teardown);
        self::assertStringNotContainsString('|| true', $teardown);
    }

    #[Test]
    public function configuredPortsAreUsedWithoutHardcodingTheOldValues(): void
    {
        $ci = self::repoFile('.github/workflows/ci.yml');

        self::assertStringContainsString('bin/host-cluster-file.sh > fdb.cluster', $ci);
        self::assertStringContainsString('FDB_REBOOT_TEST_IP=${SERVER1_IP}:${FDB_SERVER_1_CONTAINER_PORT}', $ci);
        self::assertStringNotContainsString('127.0.0.1:4500,127.0.0.1:4501,127.0.0.1:4502', $ci);
        self::assertStringNotContainsString('SERVER1_IP}:4510', $ci);
    }

    private static function repoFile(string $relative): string
    {
        $path = dirname(__DIR__, 2) . '/' . $relative;
        $contents = file_get_contents($path);
        if ($contents === false) {
            throw new RuntimeException(sprintf('unable to read %s', $relative));
        }

        return $contents;
    }
}
