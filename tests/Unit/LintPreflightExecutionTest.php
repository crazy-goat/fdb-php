<?php

declare(strict_types=1);

namespace CrazyGoat\FoundationDB\Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * Execution guard for the `bin/lint.sh` preflight (#205, follow-up of #182).
 *
 * A stub `vendor/` tree plus stub lint tools in a scratch directory prove
 * the script fails before any tool runs when a required preflight entry is
 * missing, and passes the preflight (reaching the first step) when the
 * tree is complete. Removing any entry from the preflight list in
 * `bin/lint.sh` makes the matching provider case fail, because the script
 * then starts stepping instead of refusing.
 */
final class LintPreflightExecutionTest extends TestCase
{
    private const PREFLIGHT_ENTRIES = [
        'vendor/autoload.php',
        'vendor/bin/php-cs-fixer',
        'vendor/bin/rector',
        'vendor/bin/phpstan',
    ];

    private string $scratchDir = '';

    protected function setUp(): void
    {
        $root = dirname(__DIR__, 2);
        $this->scratchDir = sys_get_temp_dir()
            . '/fdb-lint-preflight-' . getmypid() . '-' . bin2hex(random_bytes(6));

        foreach (['bin', 'vendor/bin', 'stubbin'] as $dir) {
            $path = $this->scratchDir . '/' . $dir;
            if (!mkdir($path, 0777, true) && !is_dir($path)) {
                throw new RuntimeException('cannot create scratch dir ' . $dir);
            }
        }
        foreach (['bin/lint.sh', '.lint-tools.env'] as $file) {
            if (!copy($root . '/' . $file, $this->scratchDir . '/' . $file)) {
                throw new RuntimeException('cannot copy ' . $file);
            }
        }
        foreach (self::PREFLIGHT_ENTRIES as $entry) {
            $this->writeExecutableStub($entry, "#!/bin/sh\nexit 0\n");
        }
        $this->writeToolStubs();
    }

    protected function tearDown(): void
    {
        $this->removeDir($this->scratchDir);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function missingPreflightEntryProvider(): array
    {
        $cases = [];
        foreach (self::PREFLIGHT_ENTRIES as $entry) {
            $cases[$entry] = [$entry];
        }

        return $cases;
    }

    #[Test]
    #[DataProvider('missingPreflightEntryProvider')]
    public function missingEntryFailsAtPreflightBeforeAnyStep(string $missingEntry): void
    {
        $path = $this->scratchDir . '/' . $missingEntry;
        self::assertFileExists($path);
        unlink($path);

        $result = $this->runLintScript(30);

        self::assertSame(1, $result['exit'], 'the preflight must exit 1');
        self::assertStringContainsString('Composer dependencies are missing', $result['output']);
        self::assertStringContainsString($missingEntry, $result['output'], 'the message must name the missing entry');
        self::assertStringNotContainsString('==>', $result['output'], 'no lint step may run before the preflight refusal');
    }

    #[Test]
    public function completeVendorTreePassesThePreflight(): void
    {
        $result = $this->runLintScript(30);

        self::assertStringNotContainsString('Composer dependencies are missing', $result['output']);
        self::assertStringContainsString('==>', $result['output'], 'a complete tree must reach the first lint step');
    }

    /**
     * Run the scratch `bin/lint.sh` with stub tools first on PATH and a
     * PHP-side deadline, so no host `timeout` binary is required.
     *
     * @return array{exit: int, output: string}
     */
    private function runLintScript(int $timeoutSeconds): array
    {
        $env = getenv();
        $env['PATH'] = $this->scratchDir . '/stubbin' . PATH_SEPARATOR . ($env['PATH'] ?? '');

        $descriptors = [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ];
        $pipes = [];
        $process = proc_open(['bash', 'bin/lint.sh'], $descriptors, $pipes, $this->scratchDir, $env);
        self::assertIsResource($process);
        fclose($pipes[0]);
        stream_set_blocking($pipes[1], false);
        stream_set_blocking($pipes[2], false);

        $output = '';
        $deadline = microtime(true) + $timeoutSeconds;
        $timedOut = false;
        $exitCode = null;
        while (true) {
            $read = [$pipes[1], $pipes[2]];
            $write = null;
            $except = null;
            $ready = stream_select($read, $write, $except, 0, 200000);
            if ($ready === false) {
                break;
            }
            foreach ($read as $pipe) {
                $chunk = fread($pipe, 8192);
                if (is_string($chunk) && $chunk !== '') {
                    $output .= $chunk;
                }
            }
            $status = proc_get_status($process);
            if (!$status['running']) {
                // Read the exit code here: on PHP 8.2 proc_close() reports
                // -1 once proc_get_status() has consumed the retval.
                $exitCode = $status['exitcode'] >= 0 ? $status['exitcode'] : null;
                break;
            }
            if (microtime(true) >= $deadline) {
                $timedOut = true;
                proc_terminate($process, 9);
                break;
            }
        }
        fclose($pipes[1]);
        fclose($pipes[2]);
        $closeExit = proc_close($process);
        $exit = $exitCode ?? $closeExit;

        if ($timedOut) {
            self::fail('lint.sh exceeded the ' . $timeoutSeconds . 's deadline: ' . $output);
        }

        return ['exit' => $exit, 'output' => $output];
    }

    private function writeToolStubs(): void
    {
        $envFile = (string) file_get_contents($this->scratchDir . '/.lint-tools.env');
        $versions = [];
        foreach (['LINT_SHELLCHECK_VERSION', 'LINT_HADOLINT_VERSION', 'LINT_ACTIONLINT_VERSION'] as $name) {
            if (preg_match('/^' . $name . '=(\S+)/m', $envFile, $matches) !== 1) {
                throw new RuntimeException('cannot read ' . $name . ' from .lint-tools.env');
            }
            $versions[$name] = $matches[1];
        }
        $tools = [
            'shellcheck' => $versions['LINT_SHELLCHECK_VERSION'],
            'hadolint' => $versions['LINT_HADOLINT_VERSION'],
            'actionlint' => $versions['LINT_ACTIONLINT_VERSION'],
        ];
        foreach ($tools as $tool => $version) {
            $script = "#!/bin/sh\nif [ \"\$1\" = \"--version\" ]; then echo \"{$tool} {$version}\"; fi\nexit 0\n";
            $this->writeExecutableStub('stubbin/' . $tool, $script);
        }
    }

    private function writeExecutableStub(string $relativePath, string $content): void
    {
        $path = $this->scratchDir . '/' . $relativePath;
        if (file_put_contents($path, $content) === false) {
            throw new RuntimeException('cannot write stub ' . $relativePath);
        }
        if (!chmod($path, 0755)) {
            throw new RuntimeException('cannot chmod stub ' . $relativePath);
        }
    }

    private function removeDir(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        $items = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($items as $item) {
            if (!$item instanceof \SplFileInfo) {
                continue;
            }
            $path = $item->getPathname();
            if ($item->isDir()) {
                rmdir($path);
            } else {
                unlink($path);
            }
        }
        rmdir($dir);
    }
}
