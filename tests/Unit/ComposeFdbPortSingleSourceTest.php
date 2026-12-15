<?php

declare(strict_types=1);

namespace CrazyGoat\FoundationDB\Tests\Unit;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * Guards the single source of the FDB port numbers (#189).
 *
 * The five `FDB_*_CONTAINER_PORT` values in `.env` are the source of truth:
 * `docker-compose.yml` references them for every service's `FDB_PORT`, the
 * port-mapping target and default, and the coordinator string, and
 * `bin/host-cluster-file.sh` builds the host-side cluster file from the same
 * values. These tests fail if a port literal returns to the compose file, and
 * they change a port to check that Compose and the script follow it. Expected
 * values come from `.env` or from the override, never from a literal port.
 */
final class ComposeFdbPortSingleSourceTest extends TestCase
{
    /**
     * The five container port variables in `.env`.
     *
     * @var list<string>
     */
    private const CONTAINER_PORTS = [
        'FDB_COORD_1_CONTAINER_PORT',
        'FDB_COORD_2_CONTAINER_PORT',
        'FDB_COORD_3_CONTAINER_PORT',
        'FDB_SERVER_1_CONTAINER_PORT',
        'FDB_SERVER_2_CONTAINER_PORT',
    ];

    /**
     * Backup path of `.env.worktree` while it is hidden from the script.
     */
    private ?string $worktreeEnvBackup = null;

    /**
     * Hide `.env.worktree` for the duration of each test.
     *
     * `bin/worktree.sh` writes random free host ports there, and
     * `bin/host-cluster-file.sh` loads the file when it exists. Without this
     * isolation the host-cluster tests print the worktree host ports instead
     * of the `.env` values they assert (issue #200). CI checkouts have no
     * `.env.worktree`, which hid the defect there.
     */
    protected function setUp(): void
    {
        $worktreeEnv = $this->root() . '/.env.worktree';
        $backup = $worktreeEnv . '.phpunit-bak-' . getmypid();

        // Recover first: an interrupted earlier run of this class can leave
        // .env.worktree renamed aside. A backup without the live file means
        // the live file is the one that was hidden; put it back before
        // anything else decides, so the original ports are never lost. A
        // backup next to a live file is ambiguous (the file was recreated
        // meanwhile); stop loudly instead of guessing.
        if (is_file($backup)) {
            self::assertFileDoesNotExist(
                $worktreeEnv,
                'both .env.worktree and its test backup exist; restore the backup by hand, then remove it',
            );
            self::assertTrue(rename($backup, $worktreeEnv), 'unable to restore .env.worktree from an interrupted test run');
        }
        // Stale backups of other (dead) processes hold the same hazard.
        foreach (glob($worktreeEnv . '.phpunit-bak-*') ?: [] as $staleBackup) {
            self::assertFileDoesNotExist(
                $worktreeEnv,
                sprintf('stale test backup %s exists next to .env.worktree; restore or remove it by hand', $staleBackup),
            );
            self::assertTrue(
                rename($staleBackup, $worktreeEnv),
                sprintf('unable to restore .env.worktree from stale backup %s', $staleBackup),
            );
        }

        if (!is_file($worktreeEnv)) {
            return;
        }

        // The backup name carries this process id: two PHPUnit processes in
        // one checkout use different backups instead of racing on one name.
        // The rename itself still moves the shared file, so parallel runs in
        // one checkout remain unsupported; the loser fails loudly below.
        self::assertTrue(
            rename($worktreeEnv, $backup),
            'unable to hide .env.worktree for the test (parallel run in the same checkout?)',
        );
        $this->worktreeEnvBackup = $backup;
    }

    protected function tearDown(): void
    {
        if ($this->worktreeEnvBackup === null) {
            return;
        }
        $worktreeEnv = $this->root() . '/.env.worktree';
        if (is_file($worktreeEnv)) {
            throw new RuntimeException(sprintf(
                '.env.worktree reappeared during the test; the hidden original stays at %s (restore it by hand)',
                $this->worktreeEnvBackup,
            ));
        }
        self::assertTrue(
            rename($this->worktreeEnvBackup, $worktreeEnv),
            sprintf('unable to restore .env.worktree from %s', $this->worktreeEnvBackup),
        );
        $this->worktreeEnvBackup = null;
    }

    /**
     * Host override variable and the container port it defaults to.
     *
     * @var array<int, array{string, string}>
     */
    private const PORT_PAIRS = [
        ['FDB_COORD_1_PORT', 'FDB_COORD_1_CONTAINER_PORT'],
        ['FDB_COORD_2_PORT', 'FDB_COORD_2_CONTAINER_PORT'],
        ['FDB_COORD_3_PORT', 'FDB_COORD_3_CONTAINER_PORT'],
        ['FDB_SERVER_1_PORT', 'FDB_SERVER_1_CONTAINER_PORT'],
        ['FDB_SERVER_2_PORT', 'FDB_SERVER_2_CONTAINER_PORT'],
    ];

    #[Test]
    public function envDefinesEveryContainerPortExactlyOnce(): void
    {
        $env = $this->repoFile('.env');

        foreach (self::CONTAINER_PORTS as $name) {
            self::assertSame(
                1,
                preg_match_all('/^' . $name . '=([0-9]+)$/m', $env),
                sprintf('.env must define %s exactly once as a number', $name),
            );
        }
        self::assertCount(count(self::CONTAINER_PORTS), array_unique($this->envPorts()), 'the five ports must differ');
    }

    #[Test]
    public function composeFileContainsNoHardcodedFdbPort(): void
    {
        $compose = $this->repoFile('docker-compose.yml');

        foreach ($this->envPorts() as $name => $port) {
            self::assertStringNotContainsString(
                $port,
                $compose,
                sprintf(
                    'docker-compose.yml must not contain the literal port %s (%s); reference ${%s} instead',
                    $port,
                    $name,
                    $name,
                ),
            );
        }
    }

    #[Test]
    public function fdbHealthchecksRequireTraceLiveProcessAndNoFatalBlobManagerDied(): void
    {
        $compose = $this->repoFile('docker-compose.yml');

        self::assertStringContainsString(
            'c=$$(ls -t /var/fdb/logs/*.xml',
            $compose,
            'the per-service healthcheck must require a trace file (issue #172)',
        );
        self::assertStringContainsString(
            '$$d/comm',
            $compose,
            'the liveness scan must read comm files under /proc with Compose escaping',
        );
        self::assertStringContainsString(
            '= \"fdbserver\"',
            $compose,
            'the service is healthy only while an fdbserver process is live',
        );
        self::assertStringContainsString(
            'tail -n 1); [ -z \"$$last\" ] || printf \'%s\' \"$$last\" | grep -q \'Error=\"worker_removed\"\'',
            $compose,
            'only the last BlobManagerDied event counts; worker_removed is benign',
        );
        self::assertStringContainsString(
            'json=$$(timeout 5',
            $compose,
            'the fdb-config check must capture status json (fail closed, issue #172)',
        );
        self::assertStringContainsString(
            '\"blob_worker_missing\": *true',
            $compose,
            'the fdb-config healthcheck must grep the blob_worker_missing flag',
        );
    }

    #[Test]
    public function renderedFdbHealthcheckKeepsTheTraceGuard(): void
    {
        $this->requireDockerCompose();
        $config = $this->composeConfig([]);
        $service = $this->service($config, 'fdb-server-1');
        $healthcheck = $service['healthcheck'] ?? null;
        self::assertIsArray($healthcheck);
        $test = $healthcheck['test'] ?? null;
        self::assertIsArray($test, 'fdb-server-1 must define a healthcheck test');
        $parts = [];
        foreach ($test as $part) {
            self::assertIsString($part);
            $parts[] = $part;
        }
        $rendered = implode("\n", $parts);

        self::assertStringContainsString('BlobManagerDied', $rendered);
        self::assertStringNotContainsString(
            'backup_invalid_url',
            $rendered,
            'the old single-string grep is gone (issue #172)',
        );
        self::assertStringContainsString(
            'c=$$(ls -t',
            $rendered,
            'Compose config keeps the $$ escape; the container receives a single $',
        );

        $configService = $this->service($config, 'fdb-config');
        $configHealthcheck = $configService['healthcheck'] ?? null;
        self::assertIsArray($configHealthcheck);
        $configTest = $configHealthcheck['test'] ?? null;
        self::assertIsArray($configTest, 'fdb-config must define a healthcheck test');
        $configParts = [];
        foreach ($configTest as $part) {
            self::assertIsString($part);
            $configParts[] = $part;
        }
        $renderedConfig = implode("\n", $configParts);

        self::assertStringContainsString('status json', $renderedConfig);
        self::assertStringContainsString(
            'json=$$(timeout 5',
            $renderedConfig,
            'the status json output must be captured so a failed call fails closed',
        );
        self::assertStringContainsString('blob_worker_missing', $renderedConfig);
    }

    #[Test]
    public function coordinatorStringIsBuiltFromContainerPortVariables(): void
    {
        self::assertStringContainsString(
            'docker:docker@fdb-coord-1:${FDB_COORD_1_CONTAINER_PORT},'
            . 'fdb-coord-2:${FDB_COORD_2_CONTAINER_PORT},'
            . 'fdb-coord-3:${FDB_COORD_3_CONTAINER_PORT}',
            $this->repoFile('docker-compose.yml'),
        );
    }

    #[Test]
    public function everyFdbServiceUsesTheContainerPortForEnvAndMapping(): void
    {
        $compose = $this->repoFile('docker-compose.yml');

        foreach (self::PORT_PAIRS as [$hostPort, $containerPort]) {
            self::assertStringContainsString(
                sprintf('FDB_PORT: ${%s}', $containerPort),
                $compose,
                sprintf('a service env must read %s', $containerPort),
            );
            self::assertStringContainsString(
                sprintf('${%s:-${%s}}:${%s}', $hostPort, $containerPort, $containerPort),
                $compose,
                sprintf('the %s mapping must default to %s', $hostPort, $containerPort),
            );
        }
    }

    #[Test]
    public function hostClusterFilePrintsTheEnvPorts(): void
    {
        $ports = $this->envPorts();

        self::assertSame(
            $this->hostClusterFile($ports['FDB_COORD_1_CONTAINER_PORT'], $ports['FDB_COORD_2_CONTAINER_PORT'], $ports['FDB_COORD_3_CONTAINER_PORT']),
            $this->runInRepo(['bash', 'bin/host-cluster-file.sh'], []),
        );
    }

    #[Test]
    public function hostClusterFileFollowsAContainerPortChange(): void
    {
        $ports = $this->envPorts();
        $changed = $this->unusedPort();

        self::assertSame(
            $this->hostClusterFile($ports['FDB_COORD_1_CONTAINER_PORT'], $changed, $ports['FDB_COORD_3_CONTAINER_PORT']),
            $this->runInRepo(['bash', 'bin/host-cluster-file.sh'], ['FDB_COORD_2_CONTAINER_PORT' => $changed]),
        );
    }

    #[Test]
    public function hostClusterFilePrefersTheHostPort(): void
    {
        $ports = $this->envPorts();
        $hostPort = $this->unusedPort();

        self::assertSame(
            $this->hostClusterFile($hostPort, $ports['FDB_COORD_2_CONTAINER_PORT'], $ports['FDB_COORD_3_CONTAINER_PORT']),
            $this->runInRepo(['bash', 'bin/host-cluster-file.sh'], ['FDB_COORD_1_PORT' => $hostPort]),
        );
    }

    #[Test]
    public function composeFollowsAContainerPortChange(): void
    {
        $this->requireDockerCompose();
        $ports = $this->envPorts();
        $changed = $this->unusedPort();

        $config = $this->composeConfig(['FDB_COORD_2_CONTAINER_PORT' => $changed]);

        self::assertSame($changed, $this->serviceEnv($config, 'fdb-coord-2', 'FDB_PORT'));
        self::assertSame([$changed, $changed], $this->servicePort($config, 'fdb-coord-2'));
        self::assertStringContainsString(
            'fdb-coord-2:' . $changed . ',',
            $this->serviceEnv($config, 'fdb-config', 'FDB_CLUSTER_FILE_CONTENTS'),
        );
        self::assertSame($ports['FDB_COORD_1_CONTAINER_PORT'], $this->serviceEnv($config, 'fdb-coord-1', 'FDB_PORT'));
    }

    #[Test]
    public function composeReadsEnvAndWorktreeEnvFiles(): void
    {
        $this->requireDockerCompose();
        $ports = $this->envPorts();
        $hostPort = $this->unusedPort();
        $worktreeEnv = tempnam(sys_get_temp_dir(), 'env-worktree-');
        self::assertIsString($worktreeEnv);

        try {
            file_put_contents($worktreeEnv, "COMPOSE_PROJECT_NAME=fdb-port-test\nFDB_SERVER_1_PORT={$hostPort}\n");
            $config = $this->composeConfig([
                'COMPOSE_ENV_FILES' => $this->root() . '/.env,' . $worktreeEnv,
            ]);
        } finally {
            unlink($worktreeEnv);
        }

        self::assertSame(
            [$ports['FDB_SERVER_1_CONTAINER_PORT'], $hostPort],
            $this->servicePort($config, 'fdb-server-1'),
        );
    }

    /**
     * The container ports as `.env` defines them.
     *
     * @return non-empty-array<string, string>
     */
    private function envPorts(): array
    {
        $env = $this->repoFile('.env');
        $ports = [];
        foreach (self::CONTAINER_PORTS as $name) {
            if (preg_match('/^' . $name . '=([0-9]+)$/m', $env, $match) !== 1) {
                throw new RuntimeException(sprintf('.env does not define %s', $name));
            }
            $ports[$name] = $match[1];
        }

        return $ports;
    }

    /** A port that differs from every port in `.env`. */
    private function unusedPort(): string
    {
        return (string) (max(array_map(intval(...), $this->envPorts())) + 1000);
    }

    private function hostClusterFile(string $port1, string $port2, string $port3): string
    {
        return sprintf('docker:docker@127.0.0.1:%s,127.0.0.1:%s,127.0.0.1:%s', $port1, $port2, $port3);
    }

    private function requireDockerCompose(): void
    {
        exec('docker compose version 2>/dev/null', $output, $exitCode);
        if ($exitCode !== 0) {
            self::markTestSkipped('docker compose is not available');
        }
    }

    /**
     * `docker compose config` of the repo's compose file.
     *
     * @param array<string, string> $env
     * @return array<mixed>
     */
    private function composeConfig(array $env): array
    {
        $json = $this->runInRepo(['docker', 'compose', '--project-directory', $this->root(), 'config', '--format', 'json'], $env);
        $config = json_decode($json, true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($config);

        return $config;
    }

    /**
     * @param array<mixed> $config
     * @return array<mixed>
     */
    private function service(array $config, string $service): array
    {
        $services = $config['services'] ?? null;
        self::assertIsArray($services, 'compose config has no services');
        $definition = $services[$service] ?? null;
        self::assertIsArray($definition, sprintf('compose config has no service %s', $service));

        return $definition;
    }

    /**
     * @param array<mixed> $config
     */
    private function serviceEnv(array $config, string $service, string $name): string
    {
        $environment = $this->service($config, $service)['environment'] ?? null;
        self::assertIsArray($environment, sprintf('%s has no environment', $service));
        $value = $environment[$name] ?? null;
        self::assertIsString($value, sprintf('%s has no %s', $service, $name));

        return $value;
    }

    /**
     * Container port and published host port of the service's only mapping.
     *
     * @param array<mixed> $config
     * @return array{string, string}
     */
    private function servicePort(array $config, string $service): array
    {
        $ports = $this->service($config, $service)['ports'] ?? null;
        self::assertIsArray($ports, sprintf('%s has no ports', $service));
        $mapping = $ports[0] ?? null;
        self::assertIsArray($mapping, sprintf('%s has no port mapping', $service));
        self::assertIsScalar($mapping['target'] ?? null);
        self::assertIsScalar($mapping['published'] ?? null);

        return [(string) $mapping['target'], (string) $mapping['published']];
    }

    /**
     * Run a command in the repo root with the given variables on top of an
     * environment that has no FDB, Compose or host-id variables of its own.
     *
     * @param list<string> $command
     * @param array<string, string> $env
     */
    private function runInRepo(array $command, array $env): string
    {
        $base = array_filter(
            getenv(),
            static fn(string $name): bool => preg_match('/^(FDB_|COMPOSE_|HOST_[UG]ID$)/', $name) !== 1,
            ARRAY_FILTER_USE_KEY,
        );
        $process = proc_open(
            $command,
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            $this->root(),
            array_merge($base, $env),
        );
        if (!is_resource($process)) {
            throw new RuntimeException(sprintf('unable to run %s', implode(' ', $command)));
        }
        $stdout = (string) stream_get_contents($pipes[1]);
        $stderr = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $exitCode = proc_close($process);

        self::assertSame(0, $exitCode, sprintf('%s failed: %s', implode(' ', $command), $stderr));

        return trim($stdout);
    }

    private function root(): string
    {
        return dirname(__DIR__, 2);
    }

    private function repoFile(string $relative): string
    {
        $contents = file_get_contents($this->root() . '/' . $relative);
        if ($contents === false) {
            throw new RuntimeException(sprintf('unable to read %s', $relative));
        }

        return $contents;
    }
}
