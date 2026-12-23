<?php

declare(strict_types=1);
/**
 * This file is part of Hyperf.
 *
 * @link     https://www.hyperf.io
 * @document https://hyperf.wiki
 * @contact  group@hyperf.io
 * @license  https://github.com/hyperf/hyperf/blob/master/LICENSE
 */

namespace HyperfTest\XxlJob\Infrastructure\Os;

use Hyperf\XxlJob\Infrastructure\Engine\RuntimeEnvironment;
use Hyperf\XxlJob\Infrastructure\Os\ProcessInspector;
use Hyperf\XxlJob\Infrastructure\Os\ProcessTreeKiller;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Exception\ProcessSignaledException;
use Symfony\Component\Process\Exception\ProcessTimedOutException;
use Symfony\Component\Process\Process;

/**
 * @internal
 * @covers \Hyperf\XxlJob\Infrastructure\Os\ProcessTreeKiller
 */
class ProcessTreeKillerTest extends TestCase
{
    public function testDescendantPidsTraversesRecursivelyAndPreventsCycles(): void
    {
        $inspector = new class extends ProcessInspector {
            public function findDirectChildPids(int $ppid): array
            {
                return match ($ppid) {
                    100 => [200, 201],
                    200 => [300],
                    300 => [400],
                    400 => [100],
                    default => [],
                };
            }
        };
        $killer = new ProcessTreeKiller($inspector, new RuntimeEnvironment(null));

        self::assertSame(['400', '300', '201', '200'], $killer->descendantPids(100));
        self::assertSame([], $killer->descendantPids(0));
    }

    public function testKillProcessTreeRejectsInvalidPid(): void
    {
        $killer = new ProcessTreeKiller(new ProcessInspector(), new RuntimeEnvironment(null));

        self::assertFalse($killer->killProcessTree(null, null));
        self::assertFalse($killer->killProcessTree(null, 0));
    }

    public function testStopProcessTerminatesDescendantProcesses(): void
    {
        if (! is_dir('/proc')) {
            $this->markTestSkipped('Process tree termination requires Linux /proc.');
        }
        $pidFile = sys_get_temp_dir() . '/xxl_job_child_' . uniqid('', true);
        $inspector = new ProcessInspector();
        $killer = new ProcessTreeKiller($inspector, new RuntimeEnvironment(null));
        $process = new Process(['bash', '-c', sprintf('sleep 30 & echo $! > %s; wait', escapeshellarg($pidFile))]);
        $process->start();
        try {
            $deadline = microtime(true) + 3;
            while (! is_file($pidFile) || trim((string) file_get_contents($pidFile)) === '') {
                if (microtime(true) >= $deadline) {
                    self::fail('Child process pid was not written in time.');
                }
                usleep(10000);
            }
            $childPid = (int) trim((string) file_get_contents($pidFile));
            self::assertGreaterThan(0, $childPid);
            self::assertNotNull($inspector->readStartTime($childPid));

            $killer->stopProcess($process);

            self::assertFalse($process->isRunning());
            self::assertNull($inspector->readStartTime($childPid));
        } finally {
            @unlink($pidFile);
            if ($process->isRunning()) {
                $process->stop();
            }
        }
    }

    public function testWaitProcessTimeoutKillsDescendantProcesses(): void
    {
        if (! is_dir('/proc')) {
            $this->markTestSkipped('Process tree termination requires Linux /proc.');
        }
        $pidFile = sys_get_temp_dir() . '/xxl_job_wait_child_' . uniqid('', true);
        $inspector = new ProcessInspector();
        $killer = new ProcessTreeKiller($inspector, new RuntimeEnvironment(null));
        $process = new Process(['bash', '-c', sprintf('sleep 30 & echo $! > %s; wait', escapeshellarg($pidFile))]);
        $process->start();
        try {
            $deadline = microtime(true) + 3;
            while (! is_file($pidFile) || trim((string) file_get_contents($pidFile)) === '') {
                if (microtime(true) >= $deadline) {
                    self::fail('Child process pid was not written in time.');
                }
                usleep(10000);
            }
            $childPid = (int) trim((string) file_get_contents($pidFile));
            self::assertGreaterThan(0, $childPid);
            self::assertNotNull($inspector->readStartTime($childPid));

            try {
                $killer->waitProcess($process, 0.5);
                self::fail('waitProcess should throw ProcessTimedOutException on timeout.');
            } catch (ProcessTimedOutException) {
            }

            self::assertFalse($process->isRunning());
            self::assertNull($inspector->readStartTime($childPid));
        } finally {
            @unlink($pidFile);
            if ($process->isRunning()) {
                $process->stop();
            }
        }
    }

    public function testKillProcessTreeSucceedsWhenDescendantAlreadyExited(): void
    {
        $shortProcess = new Process([PHP_BINARY, '-r', 'exit(0);']);
        $shortProcess->start();
        $exitedPid = $shortProcess->getPid();
        $shortProcess->wait();
        self::assertIsInt($exitedPid);

        $rootProcess = new Process([PHP_BINARY, '-r', 'sleep(30);']);
        $rootProcess->start();
        try {
            $rootPid = $rootProcess->getPid();
            self::assertIsInt($rootPid);

            $inspector = new class($rootPid, $exitedPid) extends ProcessInspector {
                public function __construct(private int $rootPid, private int $exitedPid)
                {
                }

                public function findDirectChildPids(int $ppid): array
                {
                    return $ppid === $this->rootPid ? [$this->exitedPid] : [];
                }
            };
            $killer = new ProcessTreeKiller($inspector, new RuntimeEnvironment(null));

            self::assertTrue($killer->killProcessTree($rootProcess, $rootPid));
            try {
                $rootProcess->wait();
            } catch (ProcessSignaledException) {
            }
            self::assertFalse($rootProcess->isRunning());
        } finally {
            if ($rootProcess->isRunning()) {
                $rootProcess->stop();
            }
        }
    }
}
