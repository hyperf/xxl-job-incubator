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

namespace HyperfTest\XxlJob\Executor;

use FilesystemIterator;
use Hyperf\Contract\StdoutLoggerInterface;
use Hyperf\XxlJob\Api\CallbackMessage;
use Hyperf\XxlJob\Api\CallbackReporter;
use Hyperf\XxlJob\Config;
use Hyperf\XxlJob\Executor\JobExecutorProcess;
use Hyperf\XxlJob\Infrastructure\Engine\RuntimeEnvironment;
use Hyperf\XxlJob\Infrastructure\Os\ProcessInspector;
use Hyperf\XxlJob\Infrastructure\Os\ProcessTreeKiller;
use Hyperf\XxlJob\Logger\JobExecutorLoggerInterface;
use Hyperf\XxlJob\Requests\RunRequest;
use Hyperf\XxlJob\Runtime\JobRunInfoStore;
use Hyperf\XxlJob\Runtime\RunningJobRegistry;
use Hyperf\XxlJob\Runtime\RuntimePaths;
use Mockery as m;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Hyperf\XxlJob\Executor\JobEventDispatcher;
use Swoole\Coroutine;
use Symfony\Component\Process\Exception\ProcessSignaledException;
use Symfony\Component\Process\Process;

/**
 * @internal
 * @covers \Hyperf\XxlJob\Executor\JobExecutorProcess
 */
class JobExecutorProcessExecutionTest extends TestCase
{
    private Config $config;

    private string $directory;

    private RunningJobRegistry $registry;

    private JobRunInfoStore $store;

    private m\MockInterface&StdoutLoggerInterface $stdoutLogger;

    private CallbackReporter&m\MockInterface $callbackReporter;

    private JobExecutorLoggerInterface&m\MockInterface $jobExecutorLogger;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/xxl_job_process_' . uniqid('', true);
        mkdir($this->directory, 0755, true);
        $this->config = new Config();
        $this->config->setLogFileDir($this->directory . DIRECTORY_SEPARATOR);
        $this->registry = new RunningJobRegistry();
        $this->store = new JobRunInfoStore(new RuntimePaths($this->config), new ProcessInspector());
        $this->stdoutLogger = m::mock(StdoutLoggerInterface::class);
        $this->stdoutLogger->shouldReceive('debug')->byDefault();
        $this->stdoutLogger->shouldReceive('warning')->byDefault();
        $this->stdoutLogger->shouldReceive('error')->byDefault();
        $this->callbackReporter = m::mock(CallbackReporter::class);
        $this->jobExecutorLogger = m::mock(JobExecutorLoggerInterface::class);
        $this->jobExecutorLogger->shouldReceive('warning')->byDefault();
    }

    protected function tearDown(): void
    {
        m::close();
        foreach (new FilesystemIterator($this->directory, FilesystemIterator::SKIP_DOTS) as $file) {
            unlink($file->getPathname());
        }
        rmdir($this->directory);
    }

    public function testChildReadsItsOwnLogIdBeforeExecution(): void
    {
        $capture = $this->directory . '/capture.json';
        $infoPath = $this->config->getLogFileDir() . 'jobId_1.info';
        $code = sprintf(
            '$info = json_decode((string) @file_get_contents(%s), true); file_put_contents(%s, json_encode($info)); usleep(100000);',
            var_export($infoPath, true),
            var_export($capture, true),
        );
        $this->config->setStartCommand([PHP_BINARY, '-r', $code]);
        $this->callbackReporter->shouldNotReceive('failSafely');
        $request = $this->createRunRequest();
        $this->registry->put($request);

        $this->createExecutor()->executeCommand($request);
        $this->waitForCompletion();

        self::assertFileExists($capture);
        $info = json_decode((string) file_get_contents($capture), true);
        self::assertSame(100, $info['logId']);
        self::assertSame(100, $info['runRequest']['logId']);
        self::assertSame('process', $info['executorType']);
        self::assertFileDoesNotExist($infoPath);
    }

    public function testNonZeroExitCallbacksFailure(): void
    {
        $this->config->setStartCommand([PHP_BINARY, '-r', 'fwrite(STDERR, "boom"); exit(3);']);
        $this->callbackReporter->shouldReceive('failSafely')
            ->once()
            ->with(m::type(RunRequest::class), m::pattern('/boom/'));
        $request = $this->createRunRequest();
        $this->registry->put($request);

        $this->createExecutor()->executeCommand($request);
        $this->waitForCompletion();

        self::assertFileDoesNotExist($this->config->getLogFileDir() . 'jobId_1.info');
    }

    public function testStartFailureCallbacksFailure(): void
    {
        $this->config->setStartCommand(['/definitely/missing/xxl-job-php']);
        $this->callbackReporter->shouldReceive('failSafely')
            ->once()
            ->with(m::type(RunRequest::class), m::type('string'));
        $request = $this->createRunRequest();
        $this->registry->put($request);

        $this->createExecutor()->executeCommand($request);
        $this->waitForCompletion();

        self::assertFileDoesNotExist($this->config->getLogFileDir() . 'jobId_1.info');
    }

    public function testTimeoutCallbacksFailure(): void
    {
        $pidFile = $this->directory . '/child.pid';
        $code = sprintf(
            '$p = proc_open(["sleep", "30"], [0 => ["file", "/dev/null", "r"], 1 => ["file", "/dev/null", "w"], 2 => ["file", "/dev/null", "w"]], $pipes); file_put_contents(%s, proc_get_status($p)["pid"]); sleep(30);',
            var_export($pidFile, true),
        );
        $this->config->setStartCommand([PHP_BINARY, '-r', $code]);
        $this->callbackReporter->shouldReceive('failSafely')
            ->once()
            ->with(m::type(RunRequest::class), CallbackMessage::KILLED_RUNNING);
        $request = RunRequest::create(array_merge($this->createRunRequest()->jsonSerialize(), ['executorTimeout' => 1]));
        $this->registry->put($request);
        $inspector = new ProcessInspector();
        $childPid = 0;
        try {
            $this->createExecutor()->executeCommand($request);
            $this->waitForCompletion();

            $childPid = (int) trim((string) file_get_contents($pidFile));
            self::assertGreaterThan(0, $childPid);
            self::assertNull($inspector->readStartTime($childPid), 'Timed-out process left a descendant process behind.');
        } finally {
            if ($childPid > 0 && $inspector->readStartTime($childPid) !== null) {
                posix_kill($childPid, 9);
            }
        }
    }

    public function testKillPreservesKillMessageWithoutCompetingCallback(): void
    {
        $this->config->setStartCommand([PHP_BINARY, '-r', 'sleep(30);']);
        $this->callbackReporter->shouldReceive('failSafely')
            ->once()
            ->with(m::type(RunRequest::class), CallbackMessage::STOP_BY_ADMIN);

        $request = $this->createRunRequest();
        $jobRun = $this->registry->put($request);
        $executor = $this->createExecutor();
        $executor->executeCommand($request);

        try {
            $deadline = microtime(true) + 5;
            while (! $jobRun->process instanceof Process && microtime(true) < $deadline) {
                Coroutine::sleep(0.01);
            }
            self::assertInstanceOf(Process::class, $jobRun->process);

            self::assertTrue($executor->kill(1, 100, CallbackMessage::STOP_BY_ADMIN));
            $this->waitForCompletion();
        } finally {
            if ($jobRun->process instanceof Process && $jobRun->process->isRunning()) {
                $jobRun->process->stop();
            }
        }
    }

    public function testRemoteProcessKillUsesSharedPid(): void
    {
        if (! is_dir('/proc')) {
            $this->markTestSkipped('Remote process identity verification requires Linux /proc.');
        }
        $process = new Process([PHP_BINARY, '-r', 'sleep(30);']);
        $process->start();
        try {
            $pid = $process->getPid();
            self::assertIsInt($pid);
            $this->store->put($this->createRunRequest(), JobRunInfoStore::TYPE_PROCESS, $pid);
            $executor = $this->createExecutor();

            self::assertTrue($executor->kill(1, 100));
            try {
                $process->wait();
            } catch (ProcessSignaledException) {
            }
            self::assertFalse($process->isRunning());
            self::assertFileDoesNotExist($this->store->getFilePath(1));
        } finally {
            if ($process->isRunning()) {
                $process->stop();
            }
        }
    }

    public function testRemoteProcessKillRejectsReusedPidIdentity(): void
    {
        $process = new Process([PHP_BINARY, '-r', 'sleep(30);']);
        $process->start();
        try {
            $pid = $process->getPid();
            self::assertIsInt($pid);
            $this->store->put($this->createRunRequest(), JobRunInfoStore::TYPE_PROCESS, $pid);
            $path = $this->store->getFilePath(1);
            $info = json_decode((string) file_get_contents($path), true);
            $info['pidStartTime'] = ($info['pidStartTime'] ?? 0) + 1;
            file_put_contents($path, json_encode($info));
            $this->stdoutLogger->shouldReceive('error')->once()->with(m::pattern('/refusing to kill a reused pid/'));

            self::assertFalse($this->createExecutor()->kill(1, 100));
            self::assertTrue($process->isRunning());
        } finally {
            if ($process->isRunning()) {
                $process->stop();
            }
        }
    }

    public function testKillDuringLocalStartupWindowSucceeds(): void
    {
        $this->config->setStartCommand([PHP_BINARY, '-r', 'sleep(30);']);
        $this->callbackReporter->shouldReceive('failSafely')
            ->once()
            ->with(m::type(RunRequest::class), CallbackMessage::STOP_BY_ADMIN);

        $slowStore = new class(new RuntimePaths($this->config), new ProcessInspector()) extends JobRunInfoStore {
            public function put(RunRequest $request, string $executorType, ?int $pid = null): string
            {
                $path = parent::put($request, $executorType, $pid);
                Coroutine::sleep(0.1);
                return $path;
            }
        };
        $executor = new JobExecutorProcess(
            m::mock(ContainerInterface::class),
            $this->stdoutLogger,
            $this->callbackReporter,
            $this->jobExecutorLogger,
            $this->config,
            m::mock(JobEventDispatcher::class),
            $this->registry,
            $slowStore,
            new ProcessTreeKiller(new ProcessInspector(), new RuntimeEnvironment(null)),
        );
        $request = $this->createRunRequest();
        $this->registry->put($request);

        $executor->executeCommand($request);
        Coroutine::sleep(0.02);

        self::assertTrue($executor->kill(1, 100, CallbackMessage::STOP_BY_ADMIN));
        $this->waitForCompletion();
        self::assertFileDoesNotExist($this->store->getFilePath(1));
    }

    public function testKillDuringLocalStartupWindowWithoutMessageStillCallbacks(): void
    {
        $this->config->setStartCommand([PHP_BINARY, '-r', 'sleep(30);']);
        $this->callbackReporter->shouldReceive('failSafely')
            ->once()
            ->with(m::type(RunRequest::class), CallbackMessage::STOP_BY_ADMIN);

        $slowStore = new class(new RuntimePaths($this->config), new ProcessInspector()) extends JobRunInfoStore {
            public function put(RunRequest $request, string $executorType, ?int $pid = null): string
            {
                $path = parent::put($request, $executorType, $pid);
                Coroutine::sleep(0.1);
                return $path;
            }
        };
        $executor = new JobExecutorProcess(
            m::mock(ContainerInterface::class),
            $this->stdoutLogger,
            $this->callbackReporter,
            $this->jobExecutorLogger,
            $this->config,
            m::mock(JobEventDispatcher::class),
            $this->registry,
            $slowStore,
            new ProcessTreeKiller(new ProcessInspector(), new RuntimeEnvironment(null)),
        );
        $request = $this->createRunRequest();
        $this->registry->put($request);

        $executor->executeCommand($request);
        Coroutine::sleep(0.02);

        self::assertTrue($executor->kill(1, 100));
        $this->waitForCompletion();
        self::assertFileDoesNotExist($this->store->getFilePath(1));
    }

    public function testRemoteKillWaitsForPidDuringStartupWindow(): void
    {
        if (! is_dir('/proc')) {
            $this->markTestSkipped('Remote process identity verification requires Linux /proc.');
        }
        $request = $this->createRunRequest();
        $this->store->put($request, JobRunInfoStore::TYPE_PROCESS);
        $process = new Process([PHP_BINARY, '-r', 'sleep(30);']);

        Coroutine::create(function () use ($request, $process): void {
            Coroutine::sleep(0.05);
            $process->start();
            $pid = $process->getPid();
            if ($pid !== null) {
                $this->store->updatePid($request, $pid);
            }
        });

        try {
            self::assertTrue($this->createExecutor()->kill(1, 100));
            try {
                $process->wait();
            } catch (ProcessSignaledException) {
            }
            self::assertFalse($process->isRunning());
            self::assertFileDoesNotExist($this->store->getFilePath(1));
        } finally {
            if ($process->isRunning()) {
                $process->stop();
            }
        }
    }

    private function createExecutor(): JobExecutorProcess
    {
        return new JobExecutorProcess(
            m::mock(ContainerInterface::class),
            $this->stdoutLogger,
            $this->callbackReporter,
            $this->jobExecutorLogger,
            $this->config,
            m::mock(JobEventDispatcher::class),
            $this->registry,
            $this->store,
            new ProcessTreeKiller(new ProcessInspector(), new RuntimeEnvironment(null)),
        );
    }

    private function createRunRequest(): RunRequest
    {
        return RunRequest::create([
            'jobId' => 1,
            'logId' => 100,
            'logDateTime' => 123456,
            'executorHandler' => 'demo',
        ]);
    }

    private function waitForCompletion(): void
    {
        $deadline = microtime(true) + 6;
        while ($this->registry->has(1) && microtime(true) < $deadline) {
            Coroutine::sleep(0.01);
        }
        self::assertFalse($this->registry->has(1), 'Process execution did not finish before the test deadline.');
    }
}
