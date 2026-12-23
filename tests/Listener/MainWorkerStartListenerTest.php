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

namespace HyperfTest\XxlJob\Listener;

use GuzzleHttp\Psr7\Response;
use Hyperf\Contract\StdoutLoggerInterface;
use Hyperf\Coordinator\Constants;
use Hyperf\Coordinator\CoordinatorManager;
use Hyperf\Support\Reflection\ClassInvoker;
use Hyperf\XxlJob\Api\ApiRequest;
use Hyperf\XxlJob\Config;
use Hyperf\XxlJob\Exception\XxlJobException;
use Hyperf\XxlJob\Listener\MainWorkerStartListener;
use Hyperf\XxlJob\Runtime\ExecutorState;
use Hyperf\XxlJob\Runtime\RuntimePaths;
use Mockery as m;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Swoole\Coroutine;

/**
 * @internal
 * @covers \Hyperf\XxlJob\Listener\MainWorkerStartListener
 */
class MainWorkerStartListenerTest extends TestCase
{
    private string $directory;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/xxl_job_worker_start_' . uniqid('', true);
        mkdir($this->directory . '/logs', 0755, true);
        mkdir($this->directory . '/glue_scripts', 0755, true);
    }

    protected function tearDown(): void
    {
        m::close();
        CoordinatorManager::clear(Constants::WORKER_START);
        CoordinatorManager::clear(Constants::WORKER_EXIT);
        $remove = function (string $path) use (&$remove): void {
            if (! is_dir($path)) {
                return;
            }
            foreach (array_diff(scandir($path) ?: [], ['.', '..']) as $file) {
                $fullPath = $path . DIRECTORY_SEPARATOR . $file;
                is_dir($fullPath) ? $remove($fullPath) : unlink($fullPath);
            }
            rmdir($path);
        };
        $remove($this->directory);
    }

    public function testCleanupExpiredFilesRemovesLogsCallbacksAndGlueScriptsWithoutTrailingSlash(): void
    {
        $config = new Config();
        $config->setLogFileDir($this->directory . '/logs');

        $oldTime = time() - 5 * 24 * 3600;
        $oldLog = $this->directory . '/logs/1.log';
        $freshLog = $this->directory . '/logs/2.log';
        $oldCallback = $this->directory . '/logs/logId_1.callback';
        $oldScript = $this->directory . '/glue_scripts/1-100.sh';
        $freshScript = $this->directory . '/glue_scripts/2-200.sh';

        foreach ([$oldLog, $freshLog, $oldCallback, $oldScript, $freshScript] as $file) {
            file_put_contents($file, 'data');
        }
        touch($oldLog, $oldTime);
        touch($oldCallback, $oldTime);
        touch($oldScript, $oldTime);

        $logger = m::mock(StdoutLoggerInterface::class);
        $logger->shouldReceive('info')->once();

        $listener = new MainWorkerStartListener(
            $config,
            $logger,
            m::mock(ApiRequest::class),
            new RuntimePaths($config),
            new ExecutorState(),
        );
        (new ClassInvoker($listener))->cleanupExpiredFiles(3);

        self::assertFileDoesNotExist($oldLog);
        self::assertFileDoesNotExist($oldCallback);
        self::assertFileDoesNotExist($oldScript);
        self::assertFileExists($freshLog);
        self::assertFileExists($freshScript);
    }

    public function testRegisterHeartbeatWaitsForWorkerStartBeforeRegistering(): void
    {
        $config = new Config();
        $logger = m::mock(StdoutLoggerInterface::class);
        $logger->shouldReceive('info')->once();

        $registered = false;
        $apiRequest = m::mock(ApiRequest::class);
        $apiRequest->shouldReceive('registry')
            ->once()
            ->andReturnUsing(static function () use (&$registered) {
                $registered = true;
                return new Response(200, [], '{"code":200}');
            });

        $listener = new class($config, $logger, $apiRequest, new RuntimePaths($config), new ExecutorState()) extends MainWorkerStartListener {
            protected float $initialRegisterDelay = 0.02;
        };

        (new ClassInvoker($listener))->registerHeartbeat('demo', 'http://127.0.0.1:9501/', 60);
        Coroutine::sleep(0.15);
        self::assertFalse($registered);

        CoordinatorManager::until(Constants::WORKER_START)->resume();
        Coroutine::sleep(0.15);
        self::assertTrue($registered);

        CoordinatorManager::until(Constants::WORKER_EXIT)->resume();
        Coroutine::sleep(0.05);
    }

    public function testRegisterHeartbeatAbortsWhenWorkerExitsDuringStartupDelay(): void
    {
        $config = new Config();
        $logger = m::mock(StdoutLoggerInterface::class);
        $logger->shouldNotReceive('info');
        $logger->shouldNotReceive('error');

        $apiRequest = m::mock(ApiRequest::class);
        $apiRequest->shouldNotReceive('registry');

        $listener = new class($config, $logger, $apiRequest, new RuntimePaths($config), new ExecutorState()) extends MainWorkerStartListener {
            protected float $initialRegisterDelay = 0.5;
        };

        (new ClassInvoker($listener))->registerHeartbeat('demo', 'http://127.0.0.1:9501/', 60);
        CoordinatorManager::until(Constants::WORKER_START)->resume();
        Coroutine::sleep(0.02);
        CoordinatorManager::until(Constants::WORKER_EXIT)->resume();
        Coroutine::sleep(0.05);

        $this->addToAssertionCount(1);
    }

    public function testRegisterHeartbeatAbortsWhenWorkerExitsBeforeWorkerStart(): void
    {
        $config = new Config();
        $logger = m::mock(StdoutLoggerInterface::class);
        $logger->shouldNotReceive('info');
        $logger->shouldNotReceive('error');

        $apiRequest = m::mock(ApiRequest::class);
        $apiRequest->shouldNotReceive('registry');

        $listener = new MainWorkerStartListener(
            $config,
            $logger,
            $apiRequest,
            new RuntimePaths($config),
            new ExecutorState(),
        );

        (new ClassInvoker($listener))->registerHeartbeat('demo', 'http://127.0.0.1:9501/', 60);
        Coroutine::sleep(0.02);
        CoordinatorManager::until(Constants::WORKER_EXIT)->resume();
        Coroutine::sleep(0.15);

        $this->addToAssertionCount(1);
    }

    public function testRegisterHeartbeatExitsOnWorkerExitAfterFailure(): void
    {
        $config = new Config();
        $logger = m::mock(StdoutLoggerInterface::class);
        $logger->shouldReceive('error')->once()->with(m::pattern('/admin down/'));

        $apiRequest = m::mock(ApiRequest::class);
        $apiRequest->shouldReceive('registry')
            ->once()
            ->andThrow(new RuntimeException('admin down'));

        $listener = new class($config, $logger, $apiRequest, new RuntimePaths($config), new ExecutorState()) extends MainWorkerStartListener {
            protected float $initialRegisterDelay = 0.01;
        };

        $startedAt = microtime(true);
        CoordinatorManager::until(Constants::WORKER_START)->resume();
        (new ClassInvoker($listener))->registerHeartbeat('demo', 'http://127.0.0.1:9501/', 60);
        Coroutine::sleep(0.05);
        CoordinatorManager::until(Constants::WORKER_EXIT)->resume();
        Coroutine::sleep(0.05);

        self::assertLessThan(2.0, microtime(true) - $startedAt);
    }

    public function testRegisterOnceHandlesNullMsgSafely(): void
    {
        $config = new Config();
        $apiRequest = m::mock(ApiRequest::class, [$config])->makePartial();
        $apiRequest->shouldReceive('request')
            ->once()
            ->andReturn(new Response(200, [], '{"code":500,"msg":null}'));

        $listener = new MainWorkerStartListener(
            $config,
            m::mock(StdoutLoggerInterface::class),
            $apiRequest,
            new RuntimePaths($config),
            new ExecutorState(),
        );

        $this->expectException(XxlJobException::class);
        $this->expectExceptionMessage('code 500');
        (new ClassInvoker($listener))->registerOnce('demo', 'http://127.0.0.1:9501/', true);
    }
}
