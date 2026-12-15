<?php

declare(strict_types=1);

namespace CrazyGoat\FoundationDB\Tests\Unit;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * Execution guard for the `bin/lint.sh` preflight (#205, follow-up of #182).
 *
 * A stub `vendor/` tree in a scratch directory proves the script fails
 * before any tool runs when a required binary is missing, and passes the
 * preflight (reaching the first step) when the tree is complete. Removing
 * a binary from the preflight list in `bin/lint.sh` makes the first test
 * fail, because the script then starts stepping instead of refusing.
 */
final class LintPreflightExecutionTest extends TestCase
{
    private string $scratchDir = '';

    protected function setUp(): void
    {
        $this->scratchDir = sys_get_temp_dir() . '/fdb-lint-preflight-' . getmypid();
        $root = dirname(__DIR__, 2);

        foreach (['bin', 'vendor/bin'] as $dir) {
            if (!mkdir($this->scratchDir . '/' . $dir, 0777, true) && !is_dir($this->scratchDir . '/' . $dir)) {
                throw new RuntimeException('cannot create scratch dir ' . $dir);
            }
        }
        foreach (['bin/lint.sh', '.lint-tools.env'] as $file) {
            if (!copy($root . '/' . $file, $this->scratchDir . '/' . $file)) {
                throw new RuntimeException('cannot copy ' . $file);
            }
        }
        foreach (['vendor/autoload.php', 'vendor/bin/php-cs-fixer', 'vendor/bin/phpstan'] as $stub) {
            file_put_contents($this->scratchDir . '/' . $stub, "<?php // stub\n");
        }
    }

    protected function tearDown(): void
    {
        $this->removeDir($this->scratchDir);
    }

    #[Test]
    public function missingRectorFailsAtPreflightBeforeAnyStep(): void
    {
        $result = $this->runLintScript(30);

        self::assertSame(1, $result['exit'], 'the preflight must exit 1');
        self::assertStringContainsString('Composer dependencies are missing', $result['output']);
        self::assertStringContainsString('vendor/bin/rector', $result['output'], 'the message must name the missing binary');
        self::assertStringNotContainsString('==>', $result['output'], 'no lint step may run before the preflight refusal');
    }

    #[Test]
    public function completeVendorTreePassesThePreflight(): void
    {
        file_put_contents($this->scratchDir . '/vendor/bin/rector', "<?php // stub\n");

        $result = $this->runLintScript(30);

        self::assertStringNotContainsString('Composer dependencies are missing', $result['output']);
        self::assertStringContainsString('==>', $result['output'], 'a complete tree must reach the first lint step');
    }

    /**
     * @return array{exit: int, output: string}
     */
    private function runLintScript(int $timeoutSeconds): array
    {
        $timeout = trim((string) shell_exec('command -v timeout || command -v gtimeout'));
        if ($timeout === '') {
            self::markTestSkipped('no timeout/gtimeout binary to bound the lint run');
        }
        $output = [];
        $exit = 0;
        exec(
            sprintf('cd %s && %s %d bash bin/lint.sh 2>&1', escapeshellarg($this->scratchDir), $timeout, $timeoutSeconds),
            $output,
            $exit,
        );

        return ['exit' => $exit, 'output' => implode("\n", $output)];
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
