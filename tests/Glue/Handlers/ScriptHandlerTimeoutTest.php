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

namespace HyperfTest\XxlJob\Glue\Handlers;

use FilesystemIterator;
use Hyperf\Contract\StdoutLoggerInterface;
use Hyperf\XxlJob\Api\CallbackMessage;
use Hyperf\XxlJob\Api\CallbackReporter;
use Hyperf\XxlJob\Config;
use Hyperf\XxlJob\Event\AfterJobRun;
use Hyperf\XxlJob\Event\BeforeJobRun;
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
use Psr\EventDispatcher\EventDispatcherInterface;

/**
 * @internal
 * @covers \Hyperf\XxlJob\Executor\AbstractJobExecutor
 * @covers \Hyperf\XxlJob\Executor\ScriptExecutor
 */
class ScriptHandlerTimeoutTest extends TestCase
{
    private string $directory;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/xxl_job_timeout_' . uniqid('', true);
        mkdir($this->directory, 0755, true);
    }

    protected function tearDown(): void
    {
        m::close();
        $remove = function (string $path) use (&$remove): void {
            if (! is_dir($path)) {
                return;
            }
            foreach (new FilesystemIterator($path, FilesystemIterator::SKIP_DOTS) as $file) {
                $file->isDir() ? $remove($file->getPathname()) : unlink($file->getPathname());
            }
            rmdir($path);
        };
        $remove($this->directory);
    }

    public function testTimeoutKeepsDedicatedExceptionAndCallbackMessage(): void
    {
        $config = new Config();
        $config->setLogFileDir($this->directory . '/logs/');
        $registry = new RunningJobRegistry();
        $store = new JobRunInfoStore(new RuntimePaths($config), new ProcessInspector());
        $stdoutLogger = m::mock(StdoutLoggerInterface::class);
        $stdoutLogger->shouldReceive('warning')->once();
        $stdoutLogger->shouldNotReceive('error');
        $callbackReporter = m::mock(CallbackReporter::class);
        $callbackReporter->shouldReceive('fail')
            ->once()
            ->with(m::type(RunRequest::class), CallbackMessage::KILLED_RUNNING);
        $jobLogger = m::mock(JobExecutorLoggerInterface::class);
        $jobLogger->shouldReceive('info')->byDefault();
        $jobLogger->shouldReceive('warning')->once()->with(CallbackMessage::KILLED_RUNNING);
        $jobLogger->shouldNotReceive('error');
        $eventDispatcher = m::mock(EventDispatcherInterface::class);
        $eventDispatcher->shouldReceive('dispatch')->once()->with(m::type(BeforeJobRun::class));
        $eventDispatcher->shouldReceive('dispatch')->once()->with(m::type(AfterJobRun::class));
        $container = m::mock(ContainerInterface::class);
        // 命中通用 Throwable 分支才会读取 Formatter；本测试必须避开该分支
        $container->shouldNotReceive('has');

        $executor = new ScriptExecutor(
            $container,
            $stdoutLogger,
            $callbackReporter,
            $jobLogger,
            $config,
            $eventDispatcher,
            $registry,
            $store,
            new ProcessTreeKiller(new ProcessInspector(), new RuntimeEnvironment(null)),
        );
        $pidFile = $this->directory . '/child.pid';
        $script = $this->directory . '/sleep.sh';
        file_put_contents($script, sprintf("sleep 30 &\necho \$! > %s\nwait\n", escapeshellarg($pidFile)));
        $request = RunRequest::create([
            'jobId' => 1,
            'logId' => 100,
            'logDateTime' => 123456,
            'glueType' => 'GLUE_SHELL',
            'executorTimeout' => 1,
        ]);
        $registry->put($request);
        $inspector = new ProcessInspector();
        $childPid = 0;
        try {
            $executor->execute($request, static function (RunRequest $request) use ($executor, $script): void {
                $executor->executeScriptProcess($request, ['bash', $script]);
            });

            $childPid = (int) trim((string) file_get_contents($pidFile));
            self::assertGreaterThan(0, $childPid);
            self::assertNull($inspector->readStartTime($childPid), 'Timed-out script left a background child process behind.');
            self::assertFalse($registry->has(1));
            self::assertFileDoesNotExist($config->getLogFileDir() . 'jobId_1.info');
        } finally {
            if ($childPid > 0 && $inspector->readStartTime($childPid) !== null) {
                posix_kill($childPid, 9);
            }
        }
    }
}
