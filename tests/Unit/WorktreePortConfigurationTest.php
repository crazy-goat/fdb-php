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
        $script = $this->repoFile('bin/worktree.sh');

        // The discovery must match both default forms: a literal
        // (${NAME_PORT:-4500}) and the nested variable the compose file uses
        // since #189 (${NAME_PORT:-${NAME_CONTAINER_PORT}}). Requiring digits
        // after :- finds nothing in the nested form, and two worktrees then
        // publish the same host ports.
        self::assertStringContainsString("grep -rhoE '\\\$\\{[A-Z0-9_]*PORT[A-Z0-9_]*:-'", $script);
        self::assertStringContainsString('export COMPOSE_PROJECT_NAME="$project" COMPOSE_ENV_FILES="$PWD/.env,$PWD/.env.worktree"', $script);

        // Run the discovery pipeline itself over the real compose files: a
        // broken grep or sed step must fail here, not only a changed string.
        $root = dirname(__DIR__, 2);
        $output = shell_exec(
            'cd ' . escapeshellarg($root)
            . " && grep -rhoE '\\$\\{[A-Z0-9_]*PORT[A-Z0-9_]*:-' --include='*compose*.y*ml' . 2>/dev/null"
            . " | sed -E 's/^\\$\\{([A-Z0-9_]+):-.*/\\1/' | sort -u",
        );
        self::assertIsString($output, 'the worktree discovery pipeline must run');
        $names = array_values(array_filter(array_map(trim(...), explode("\n", $output))));
        sort($names);
        self::assertSame(
            ['FDB_BLOB_WORKER_PORT', 'FDB_COORD_1_PORT', 'FDB_COORD_2_PORT', 'FDB_COORD_3_PORT', 'FDB_SERVER_1_PORT', 'FDB_SERVER_2_PORT'],
            $names,
            'worktree discovery must find the six host port overrides in docker-compose.yml',
        );
    }

    #[Test]
    public function teardownLoadsBaseAndWorktreeEnvironmentAndFailsClosed(): void
    {
        $teardown = $this->repoFile('bin/worktree-teardown.sh');

        // The teardown itself must load both env files (container ports from
        // .env, host overrides from .env.worktree) and hand Compose the same
        // pair. The host-cluster script's no-clobber loading is covered
        // behaviourally by ComposeFdbPortSingleSourceTest.
        // Anchored with the newline: '. ./.env.worktree' must not satisfy it.
        self::assertStringContainsString(". ./.env\n", $teardown);
        self::assertStringContainsString('. ./.env.worktree', $teardown);
        self::assertStringContainsString('COMPOSE_ENV_FILES:-$PWD/.env,$PWD/.env.worktree', $teardown);
        self::assertStringContainsString('docker compose config >/dev/null', $teardown);
        self::assertStringContainsString('docker compose down -v --remove-orphans', $teardown);
        self::assertStringNotContainsString('|| true', $teardown);
    }

    #[Test]
    public function configuredPortsAreUsedWithoutHardcodingTheOldValues(): void
    {
        $ci = $this->repoFile('.github/workflows/ci.yml');

        self::assertStringContainsString('bin/host-cluster-file.sh > fdb.cluster', $ci);
        self::assertStringContainsString('FDB_REBOOT_TEST_IP=${SERVER1_IP}:${FDB_SERVER_1_CONTAINER_PORT}', $ci);
        self::assertStringNotContainsString('127.0.0.1:4500,127.0.0.1:4501,127.0.0.1:4502', $ci);
        self::assertStringNotContainsString('SERVER1_IP}:4510', $ci);
        self::assertStringContainsString('FDB_REBOOT_TEST_IP=172.18.0.5:${FDB_SERVER_1_CONTAINER_PORT}', $ci);
        self::assertStringNotContainsString('172.18.0.5:4510', $ci);
    }

    private function repoFile(string $relative): string
    {
        $path = dirname(__DIR__, 2) . '/' . $relative;
        $contents = file_get_contents($path);
        if ($contents === false) {
            throw new RuntimeException(sprintf('unable to read %s', $relative));
        }

        return $contents;
    }
}
