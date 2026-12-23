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
use Hyperf\XxlJob\Executor\JobEventDispatcher;
use Hyperf\XxlJob\Executor\ScriptExecutor;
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
use Swoole\Coroutine;
use Symfony\Component\Process\Exception\ProcessSignaledException;
use Symfony\Component\Process\Process;

/**
 * @internal
 * @covers \Hyperf\XxlJob\Executor\ScriptExecutor
 */
class ScriptExecutorTest extends TestCase
{
    private string $directory;

    private Config $config;

    private RunningJobRegistry $registry;

    private JobRunInfoStore $store;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/xxl_job_script_exec_' . uniqid('', true);
        mkdir($this->directory, 0755, true);
        $this->config = new Config();
        $this->config->setLogFileDir($this->directory . DIRECTORY_SEPARATOR);
        $this->registry = new RunningJobRegistry();
        $this->store = new JobRunInfoStore(new RuntimePaths($this->config), new ProcessInspector());
    }

    protected function tearDown(): void
    {
        m::close();
        foreach (new FilesystemIterator($this->directory, FilesystemIterator::SKIP_DOTS) as $file) {
            unlink($file->getPathname());
        }
        rmdir($this->directory);
    }

    public function testFastScriptKeepsRegistryUntilCallbackCompletesAndUsesScriptType(): void
    {
        $script = $this->directory . '/ok.sh';
        file_put_contents($script, 'echo hello');
        $registeredDuringCallback = false;
        $capturedType = null;
        $reporter = m::mock(CallbackReporter::class);
        $reporter->shouldReceive('success')
            ->once()
            ->andReturnUsing(function () use (&$registeredDuringCallback): void {
                $registeredDuringCallback = $this->registry->has(1);
            });
        $store = new class(new RuntimePaths($this->config), new ProcessInspector(), $capturedType) extends JobRunInfoStore {
            public function __construct(
                RuntimePaths $paths,
                ProcessInspector $inspector,
                private ?string &$capturedType,
            ) {
                parent::__construct($paths, $inspector);
            }

            public function put(RunRequest $request, string $executorType, ?int $pid = null): string
            {
                $this->capturedType = $executorType;
                return parent::put($request, $executorType, $pid);
            }
        };
        $executor = $this->createExecutor($reporter, $store);
        $request = RunRequest::create(['jobId' => 1, 'logId' => 101, 'logDateTime' => 123456, 'glueType' => 'GLUE_SHELL']);
        $this->registry->put($request);

        $executor->execute($request, static function (RunRequest $req) use ($executor, $script): void {
            $executor->executeScriptProcess($req, ['bash', $script]);
        });

        self::assertSame(JobRunInfoStore::TYPE_SCRIPT, $capturedType);
        self::assertTrue($registeredDuringCallback);
        self::assertFalse($this->registry->has(1));
        self::assertFileDoesNotExist($this->store->getFilePath(1));
    }

    public function testRemoteScriptKillUsesScriptType(): void
    {
        if (! is_dir('/proc')) {
            $this->markTestSkipped('Remote script process identity verification requires Linux /proc.');
        }
        $process = new Process([PHP_BINARY, '-r', 'sleep(30);']);
        $process->start();
        try {
            $pid = $process->getPid();
            self::assertIsInt($pid);
            $this->store->put(RunRequest::create(['jobId' => 1, 'logId' => 100, 'glueType' => 'GLUE_PHP']), JobRunInfoStore::TYPE_SCRIPT, $pid);
            $executor = $this->createExecutor(m::mock(CallbackReporter::class));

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

    public function testExternalSignalCallbacksFailure(): void
    {
        if (! function_exists('posix_kill')) {
            $this->markTestSkipped('External signal test requires posix_kill.');
        }
        $script = $this->directory . '/sleep.sh';
        file_put_contents($script, 'sleep 30');
        $reporter = m::mock(CallbackReporter::class);
        $reporter->shouldNotReceive('success');
        $reporter->shouldReceive('failSafely')
            ->once()
            ->with(m::type(RunRequest::class), m::pattern('/JobId:1 LogId:102/'));

        $executor = $this->createExecutor($reporter);
        $request = RunRequest::create(['jobId' => 1, 'logId' => 102, 'logDateTime' => 123456, 'glueType' => 'GLUE_SHELL']);
        $jobRun = $this->registry->put($request);

        $executor->runCommand($request, ['bash', $script]);

        $deadline = microtime(true) + 5;
        while ((! $jobRun->process instanceof Process || $jobRun->process->getPid() === null) && microtime(true) < $deadline) {
            Coroutine::sleep(0.01);
        }
        self::assertInstanceOf(Process::class, $jobRun->process);
        $pid = $jobRun->process->getPid();
        self::assertIsInt($pid);

        posix_kill($pid, SIGKILL);

        $deadline = microtime(true) + 5;
        while ($this->registry->has(1) && microtime(true) < $deadline) {
            Coroutine::sleep(0.01);
        }
        self::assertFalse($this->registry->has(1));
    }

    public function testKillDuringStartupWindowSucceedsWithoutSuccessCallback(): void
    {
        $script = $this->directory . '/delayed.sh';
        file_put_contents($script, 'sleep 30');
        $reporter = m::mock(CallbackReporter::class);
        $reporter->shouldNotReceive('success');
        $reporter->shouldReceive('failSafely')
            ->once()
            ->with(m::type(RunRequest::class), CallbackMessage::STOP_BY_ADMIN);

        $store = new class(new RuntimePaths($this->config), new ProcessInspector()) extends JobRunInfoStore {
            public function put(RunRequest $request, string $executorType, ?int $pid = null): string
            {
                $path = parent::put($request, $executorType, $pid);
                Coroutine::sleep(0.1);
                return $path;
            }
        };
        $executor = $this->createExecutor($reporter, $store);
        $request = RunRequest::create(['jobId' => 1, 'logId' => 103, 'logDateTime' => 123456, 'glueType' => 'GLUE_SHELL']);
        $this->registry->put($request);

        $executor->runCommand($request, ['bash', $script]);
        Coroutine::sleep(0.02);

        self::assertTrue($executor->kill(1, 103, CallbackMessage::STOP_BY_ADMIN));

        $deadline = microtime(true) + 5;
        while ($this->registry->has(1) && microtime(true) < $deadline) {
            Coroutine::sleep(0.01);
        }
        self::assertFalse($this->registry->has(1));
        self::assertFileDoesNotExist($this->store->getFilePath(1));
    }

    public function testKillDuringStartupWindowWithoutMessageStillCallbacks(): void
    {
        $script = $this->directory . '/delayed.sh';
        file_put_contents($script, 'sleep 30');
        $reporter = m::mock(CallbackReporter::class);
        $reporter->shouldNotReceive('success');
        $reporter->shouldReceive('failSafely')
            ->once()
            ->with(m::type(RunRequest::class), CallbackMessage::STOP_BY_ADMIN);

        $store = new class(new RuntimePaths($this->config), new ProcessInspector()) extends JobRunInfoStore {
            public function put(RunRequest $request, string $executorType, ?int $pid = null): string
            {
                $path = parent::put($request, $executorType, $pid);
                Coroutine::sleep(0.1);
                return $path;
            }
        };
        $executor = $this->createExecutor($reporter, $store);
        $request = RunRequest::create(['jobId' => 1, 'logId' => 104, 'logDateTime' => 123456, 'glueType' => 'GLUE_SHELL']);
        $this->registry->put($request);

        $executor->runCommand($request, ['bash', $script]);
        Coroutine::sleep(0.02);

        self::assertTrue($executor->kill(1, 104));

        $deadline = microtime(true) + 5;
        while ($this->registry->has(1) && microtime(true) < $deadline) {
            Coroutine::sleep(0.01);
        }
        self::assertFalse($this->registry->has(1));
        self::assertFileDoesNotExist($this->store->getFilePath(1));
    }

    private function createExecutor(CallbackReporter $reporter, ?JobRunInfoStore $store = null): ScriptExecutor
    {
        $events = m::mock(JobEventDispatcher::class);
        $events->shouldReceive('dispatch')->andReturnUsing(static fn (object $event): object => $event);
        return new ScriptExecutor(
            m::mock(ContainerInterface::class),
            m::mock(StdoutLoggerInterface::class)->shouldIgnoreMissing(),
            $reporter,
            m::mock(JobExecutorLoggerInterface::class)->shouldIgnoreMissing(),
            $this->config,
            $events,
            $this->registry,
            $store ?? $this->store,
            new ProcessTreeKiller(new ProcessInspector(), new RuntimeEnvironment(null)),
        );
    }
}
