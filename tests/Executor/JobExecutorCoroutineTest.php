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
use Hyperf\XxlJob\Executor\JobExecutorCoroutine;
use Hyperf\XxlJob\Infrastructure\Engine\RuntimeEnvironment;
use Hyperf\XxlJob\Infrastructure\Os\ProcessInspector;
use Hyperf\XxlJob\Logger\JobExecutorLoggerInterface;
use Hyperf\XxlJob\Requests\RunRequest;
use Hyperf\XxlJob\Runtime\JobRunInfoStore;
use Hyperf\XxlJob\Runtime\RunningJobRegistry;
use Hyperf\XxlJob\Runtime\RuntimePaths;
use Mockery as m;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\EventDispatcher\EventDispatcherInterface;
use RuntimeException;
use Swoole\Coroutine;
use Throwable;

/**
 * @internal
 * @covers \Hyperf\XxlJob\Executor\JobExecutorCoroutine
 */
class JobExecutorCoroutineTest extends TestCase
{
    private string $directory;

    private Config $config;

    private RunningJobRegistry $registry;

    private JobRunInfoStore $store;

    private m\MockInterface&StdoutLoggerInterface $stdoutLogger;

    private CallbackReporter&m\MockInterface $callbackReporter;

    private JobExecutorLoggerInterface&m\MockInterface $jobExecutorLogger;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/xxl_job_coro_' . uniqid('', true);
        mkdir($this->directory, 0755, true);
        $this->config = new Config();
        $this->config->setLogFileDir($this->directory . DIRECTORY_SEPARATOR);
        $this->registry = new RunningJobRegistry();
        $this->store = new JobRunInfoStore(new RuntimePaths($this->config), new ProcessInspector());
        $this->stdoutLogger = m::mock(StdoutLoggerInterface::class);
        $this->callbackReporter = m::mock(CallbackReporter::class);
        $this->jobExecutorLogger = m::mock(JobExecutorLoggerInterface::class);
    }

    protected function tearDown(): void
    {
        m::close();
        foreach (new FilesystemIterator($this->directory, FilesystemIterator::SKIP_DOTS) as $file) {
            unlink($file->getPathname());
        }
        rmdir($this->directory);
    }

    public function testKillWithoutLocalCoroutineIdReturnsFalse(): void
    {
        $request = $this->createRunRequest();
        $this->registry->put($request);
        $this->stdoutLogger->shouldReceive('error')->once()->with(m::pattern('/without a local coroutine id/'));
        $this->callbackReporter->shouldNotReceive('failSafely');
        $executor = $this->createExecutor();

        self::assertFalse($executor->kill(1, 100, 'stop'));
    }

    public function testKillWithOldLogIdDoesNotCancelCurrentRun(): void
    {
        $request = $this->createRunRequest();
        $jobRun = $this->registry->put($request);
        $jobRun->coroutineId = 123;
        $this->stdoutLogger->shouldNotReceive('error');
        $this->callbackReporter->shouldNotReceive('failSafely');
        $executor = $this->createExecutor();

        self::assertTrue($executor->kill(1, 99, 'stop'));
        self::assertFalse($jobRun->isKillReported());
    }

    public function testKillWithOldLogIdIgnoresNewerSharedRunInfo(): void
    {
        $this->store->put($this->createRunRequest(), JobRunInfoStore::TYPE_COROUTINE);
        $this->stdoutLogger->shouldNotReceive('error');
        $executor = $this->createExecutor();

        self::assertTrue($executor->kill(1, 99));
        self::assertFileExists($this->store->getFilePath(1));
    }

    public function testKillReportsFailureSafely(): void
    {
        $cid = Coroutine::create(static function (): void {
            try {
                Coroutine::sleep(30);
            } catch (Throwable) {
            }
        });
        $request = $this->createRunRequest();
        $jobRun = $this->registry->put($request);
        $jobRun->coroutineId = $cid;
        $this->jobExecutorLogger->shouldReceive('warning')->once()->with('stop');
        $this->callbackReporter->shouldReceive('failSafely')->once()->with($request, 'stop');
        $executor = $this->createExecutor();

        self::assertTrue($executor->kill(1, 100, 'stop'));
        self::assertTrue($jobRun->isKillReported());
        self::assertFalse(Coroutine::exists($cid));
    }

    public function testKillFailureResetsKillReportedFlag(): void
    {
        $request = $this->createRunRequest();
        $jobRun = $this->registry->put($request);
        $jobRun->coroutineId = 123;
        $runtime = new class(null) extends RuntimeEnvironment {
            public function supportsCoroutineCancel(): bool
            {
                return true;
            }

            public function cancelCoroutine(int $cid, float $timeoutSeconds = 5.0, ?callable $onError = null): bool
            {
                return false;
            }
        };
        $this->stdoutLogger->shouldReceive('error')->once()->with(m::pattern('/could not be killed/'));
        $this->callbackReporter->shouldNotReceive('failSafely');
        $executor = $this->createExecutor($runtime);

        self::assertFalse($executor->kill(1, 100, 'stop'));
        self::assertFalse($jobRun->isKillReported());
    }

    public function testCoroutineStateIsVisibleWithoutLocalRegistry(): void
    {
        $request = $this->createRunRequest();
        $this->store->put($request, JobRunInfoStore::TYPE_COROUTINE);
        $executor = $this->createExecutor();

        self::assertFalse($this->registry->has(1));
        self::assertTrue($executor->isRun(1));
    }

    public function testStaleCoroutineStateIsRemoved(): void
    {
        $this->store->put($this->createRunRequest(), JobRunInfoStore::TYPE_COROUTINE);
        $path = $this->store->getFilePath(1);
        $info = json_decode((string) file_get_contents($path), true);
        $info['ownerPid'] = 999999;
        $info['ownerStartTime'] = null;
        file_put_contents($path, json_encode($info));

        self::assertFalse($this->createExecutor()->isRun(1));
        self::assertFileDoesNotExist($path);
    }

    public function testCoroutineKillWithoutOwnerRegistrationReturnsFalse(): void
    {
        $this->store->put($this->createRunRequest(), JobRunInfoStore::TYPE_COROUTINE);
        $this->stdoutLogger->shouldReceive('error')->once()->with(m::pattern('/not running in the current process/'));

        self::assertFalse($this->createExecutor()->kill(1, 100));
        self::assertFileExists($this->store->getFilePath(1));
    }

    public function testWatcherFailureCallbacksWithoutThrowing(): void
    {
        $this->stdoutLogger->shouldReceive('error')->once()->with(m::pattern('/kill failed/'));
        $this->callbackReporter->shouldReceive('failSafely')
            ->once()
            ->with(m::type(RunRequest::class), m::pattern('/kill failed/'));
        $executor = new class(m::mock(ContainerInterface::class), $this->stdoutLogger, $this->callbackReporter, $this->jobExecutorLogger, $this->config, m::mock(EventDispatcherInterface::class), $this->registry, $this->store, new RuntimeEnvironment(null)) extends JobExecutorCoroutine {
            public function watch(RunRequest $request): void
            {
                $this->watchTimeout($request);
            }

            public function kill(int $jobId, int $logId = 0, string $msg = ''): bool
            {
                throw new RuntimeException('kill failed');
            }
        };
        $request = RunRequest::create(array_merge($this->createRunRequest()->jsonSerialize(), ['executorTimeout' => 1]));
        $this->registry->put($request);

        $executor->watch($request);
        $this->addToAssertionCount(1);
    }

    public function testTimeoutWatcherUsesStandardKilledMessage(): void
    {
        $request = RunRequest::create(array_merge($this->createRunRequest()->jsonSerialize(), ['executorTimeout' => 1]));
        $this->registry->put($request);
        $killedMsg = null;
        $executor = new class(m::mock(ContainerInterface::class), $this->stdoutLogger, $this->callbackReporter, $this->jobExecutorLogger, $this->config, m::mock(EventDispatcherInterface::class), $this->registry, $this->store, new RuntimeEnvironment(null), $killedMsg) extends JobExecutorCoroutine {
            public function __construct(
                ContainerInterface $c,
                StdoutLoggerInterface $l,
                CallbackReporter $r,
                JobExecutorLoggerInterface $jl,
                Config $cfg,
                EventDispatcherInterface $ed,
                RunningJobRegistry $reg,
                JobRunInfoStore $store,
                RuntimeEnvironment $env,
                private ?string &$captured,
            ) {
                parent::__construct($c, $l, $r, $jl, $cfg, $ed, $reg, $store, $env);
            }

            public function watch(RunRequest $request): void
            {
                $this->watchTimeout($request);
            }

            public function kill(int $jobId, int $logId = 0, string $msg = ''): bool
            {
                $this->captured = $msg;
                return true;
            }
        };

        $executor->watch($request);
        self::assertSame(CallbackMessage::KILLED_RUNNING, $killedMsg);
    }

    private function createExecutor(?RuntimeEnvironment $runtime = null): JobExecutorCoroutine
    {
        return new JobExecutorCoroutine(
            m::mock(ContainerInterface::class),
            $this->stdoutLogger,
            $this->callbackReporter,
            $this->jobExecutorLogger,
            $this->config,
            m::mock(EventDispatcherInterface::class),
            $this->registry,
            $this->store,
            $runtime ?? new RuntimeEnvironment(null),
        );
    }

    private function createRunRequest(): RunRequest
    {
        return RunRequest::create([
            'jobId' => 1,
            'logId' => 100,
            'logDateTime' => 123456,
        ]);
    }
}
