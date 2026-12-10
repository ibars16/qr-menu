<?php

namespace App\Tests\Service;

use App\Entity\MenuImportBatch;
use App\Entity\Restaurant;
use App\Service\ProcessSpawningBatchProcessingTrigger;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use Symfony\Component\Process\PhpExecutableFinder;

/**
 * The background spawn must use the CLI php the finder resolves, never
 * PHP_BINARY directly (under php-fpm that's php-fpm itself, which can't run
 * bin/console). A fake "php" shell script stands in for the binary and only
 * records its arguments — the real import command never runs, no DB, no AI.
 */
final class ProcessSpawningBatchProcessingTriggerTest extends TestCase
{
    private string $workDir;

    protected function setUp(): void
    {
        $this->workDir = sys_get_temp_dir() . '/spawn-trigger-test-' . bin2hex(random_bytes(6));
        mkdir($this->workDir);
    }

    protected function tearDown(): void
    {
        $files = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($this->workDir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($files as $file) {
            $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
        }
        rmdir($this->workDir);
    }

    public function testSpawnsTheBinaryTheFinderResolves(): void
    {
        $argsFile = $this->workDir . '/args.txt';
        $fakePhp = $this->workDir . '/fake-php';
        file_put_contents($fakePhp, "#!/bin/sh\necho \"\$@\" > " . escapeshellarg($argsFile) . "\n");
        chmod($fakePhp, 0755);

        $logger = $this->logger();
        $trigger = new ProcessSpawningBatchProcessingTrigger($this->workDir, 'prod', $this->workDir . '/log', $logger, $this->finder($fakePhp));
        $trigger->trigger($this->batch(42));

        // The real work is backgrounded: give the detached fake binary a moment.
        for ($i = 0; $i < 50 && !is_file($argsFile); ++$i) {
            usleep(20_000);
        }

        self::assertFileExists($argsFile);
        self::assertSame($this->workDir . '/bin/console app:menu-import:process-batch 42 --env=prod', trim(file_get_contents($argsFile)));
        self::assertSame([], $logger->records);
    }

    public function testAppendsStdoutAndStderrToTheMenuImportLog(): void
    {
        $logFile = $this->workDir . '/log/menu-import.log';
        mkdir($this->workDir . '/log');
        file_put_contents($logFile, "earlier line\n");
        $fakePhp = $this->fakePhp("echo \"out \$3\"\necho \"err \$3\" >&2\n");

        $logger = $this->logger();
        (new ProcessSpawningBatchProcessingTrigger($this->workDir, 'prod', $this->workDir . '/log', $logger, $this->finder($fakePhp)))
            ->trigger($this->batch(42));

        $this->waitFor(fn () => str_contains((string) file_get_contents($logFile), 'err 42'));
        $log = file_get_contents($logFile);
        self::assertStringStartsWith("earlier line\n", $log, 'appended, never truncated');
        self::assertStringContainsString('out 42', $log);
        self::assertStringContainsString('err 42', $log);
        self::assertSame([], $logger->records);
    }

    public function testCreatesTheLogsDirWhenMissing(): void
    {
        $logFile = $this->workDir . '/new/logs/menu-import.log';
        $fakePhp = $this->fakePhp("echo \"out \$3\"\n");

        (new ProcessSpawningBatchProcessingTrigger($this->workDir, 'prod', $this->workDir . '/new/logs', $this->logger(), $this->finder($fakePhp)))
            ->trigger($this->batch(5));

        $this->waitFor(fn () => is_file($logFile) && str_contains((string) file_get_contents($logFile), 'out 5'));
        self::assertStringContainsString('out 5', file_get_contents($logFile));
    }

    public function testStillSpawnsWithAWarningWhenTheLogCanNotBeWritten(): void
    {
        // A regular file where the logs dir should be: mkdir fails, even as root.
        file_put_contents($this->workDir . '/not-a-dir', '');
        $argsFile = $this->workDir . '/args.txt';
        $fakePhp = $this->fakePhp('echo "$@" > ' . escapeshellarg($argsFile) . "\n");

        $logger = $this->logger();
        (new ProcessSpawningBatchProcessingTrigger($this->workDir, 'prod', $this->workDir . '/not-a-dir/log', $logger, $this->finder($fakePhp)))
            ->trigger($this->batch(9));

        $this->waitFor(fn () => is_file($argsFile));
        self::assertSame($this->workDir . '/bin/console app:menu-import:process-batch 9 --env=prod', trim(file_get_contents($argsFile)));
        self::assertCount(1, $logger->records);
        self::assertSame('warning', $logger->records[0]['level']);
        self::assertSame(9, $logger->records[0]['context']['batchId']);
    }

    public function testLogsAnErrorAndSpawnsNothingWhenNoPhpIsFound(): void
    {
        $logger = $this->logger();
        $trigger = new ProcessSpawningBatchProcessingTrigger($this->workDir, 'prod', $this->workDir . '/log', $logger, $this->finder(false));
        $trigger->trigger($this->batch(7));

        self::assertCount(1, $logger->records);
        self::assertSame('error', $logger->records[0]['level']);
        self::assertSame(7, $logger->records[0]['context']['batchId']);
    }

    public function testDefaultFinderNeverResolvesToPhpFpm(): void
    {
        $php = (new PhpExecutableFinder())->find(false);

        self::assertIsString($php);
        self::assertStringNotContainsString('php-fpm', $php);
    }

    private function fakePhp(string $body): string
    {
        $fakePhp = $this->workDir . '/fake-php';
        file_put_contents($fakePhp, "#!/bin/sh\n" . $body);
        chmod($fakePhp, 0755);

        return $fakePhp;
    }

    /** The real work is backgrounded: give the detached fake binary a moment. */
    private function waitFor(\Closure $condition): void
    {
        for ($i = 0; $i < 50 && !$condition(); ++$i) {
            usleep(20_000);
            clearstatcache();
        }
    }

    private function finder(string|false $result): PhpExecutableFinder
    {
        return new class($result) extends PhpExecutableFinder {
            public function __construct(private readonly string|false $result)
            {
                parent::__construct();
            }

            public function find(bool $includeArgs = true): string|false
            {
                return $this->result;
            }
        };
    }

    private function batch(int $id): MenuImportBatch
    {
        $batch = new MenuImportBatch(new Restaurant());
        (new \ReflectionProperty(MenuImportBatch::class, 'id'))->setValue($batch, $id);

        return $batch;
    }

    private function logger(): AbstractLogger
    {
        return new class extends AbstractLogger {
            /** @var list<array{level: string, message: string, context: array}> */
            public array $records = [];

            public function log($level, \Stringable|string $message, array $context = []): void
            {
                $this->records[] = ['level' => (string) $level, 'message' => (string) $message, 'context' => $context];
            }
        };
    }
}
