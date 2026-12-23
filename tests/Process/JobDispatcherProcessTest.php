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

namespace HyperfTest\XxlJob\Process;

use Hyperf\Contract\StdoutLoggerInterface;
use Hyperf\Process\ProcessManager;
use Hyperf\XxlJob\Api\CallbackMessage;
use Hyperf\XxlJob\Config;
use Hyperf\XxlJob\Delivery\JobPipeFileStore;
use Hyperf\XxlJob\Infrastructure\Engine\RuntimeEnvironment;
use Hyperf\XxlJob\Process\JobDispatcherProcess;
use Hyperf\XxlJob\Runtime\DispatcherState;
use Hyperf\XxlJob\Service\JobSerialExecutionService;
use Mockery as m;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Swoole\Coroutine\Http\Server as CoroutineHttpServer;

/**
 * @internal
 * @covers \Hyperf\XxlJob\Process\JobDispatcherProcess
 */
class JobDispatcherProcessTest extends TestCase
{
    protected function tearDown(): void
    {
        m::close();
        ProcessManager::setRunning(false);
    }

    public function testGracefulShutdownHasDeadlineAndFailsPendingJobs(): void
    {
        $config = new Config();
        $config->setMaxProcessLifetime(1);
        $dispatcherState = new DispatcherState();
        $pipeFileStore = m::mock(JobPipeFileStore::class);
        $pipeFileStore->shouldReceive('cleanup')->once();
        $serialService = m::mock(JobSerialExecutionService::class);
        $serialService->shouldReceive('hasPendingJobs')->andReturnTrue();
        $serialService->shouldReceive('failPendingJobs')
            ->once()
            ->with(CallbackMessage::SHUTDOWN_TIMEOUT);
        $logger = m::mock(StdoutLoggerInterface::class);
        $logger->shouldReceive('info')->byDefault();
        $logger->shouldReceive('warning')->once();
        $logger->shouldReceive('error')->byDefault();
        $container = m::mock(ContainerInterface::class);
        $container->shouldReceive('has')->andReturnFalse();
        $container->shouldReceive('get')->with(Config::class)->andReturn($config);
        $container->shouldReceive('get')->with(StdoutLoggerInterface::class)->andReturn($logger);
        $container->shouldReceive('get')->with(JobSerialExecutionService::class)->andReturn($serialService);
        $container->shouldReceive('get')->with(JobPipeFileStore::class)->andReturn($pipeFileStore);
        $container->shouldReceive('get')->with(DispatcherState::class)->andReturn($dispatcherState);
        $process = new class($container) extends JobDispatcherProcess {
            protected int $shutdownTimeout = 1;
        };
        ProcessManager::setRunning(true);
        $startedAt = microtime(true);

        $process->handle();

        // 全量并行测试时协程 sleep 抖动可能超过 5 秒，放宽上限但仍需防止退化为无限等待
        self::assertLessThan(10.0, microtime(true) - $startedAt);
        self::assertFalse($dispatcherState->isAcceptingJobs());
    }

    public function testShutdownWithMaxLifetimeDisabledFailsPendingJobs(): void
    {
        $config = new Config();
        $config->setMaxProcessLifetime(-1);
        $dispatcherState = new DispatcherState();
        $pipeFileStore = m::mock(JobPipeFileStore::class);
        $pipeFileStore->shouldReceive('cleanup')->once();
        $serialService = m::mock(JobSerialExecutionService::class);
        $serialService->shouldReceive('hasPendingJobs')->andReturnTrue();
        $serialService->shouldReceive('failPendingJobs')
            ->once()
            ->with(CallbackMessage::SHUTDOWN_TIMEOUT);
        $logger = m::mock(StdoutLoggerInterface::class);
        $logger->shouldReceive('info')->byDefault();
        $logger->shouldReceive('warning')->once();
        $logger->shouldReceive('error')->byDefault();
        $container = m::mock(ContainerInterface::class);
        $container->shouldReceive('has')->andReturnFalse();
        $container->shouldReceive('get')->with(Config::class)->andReturn($config);
        $container->shouldReceive('get')->with(StdoutLoggerInterface::class)->andReturn($logger);
        $container->shouldReceive('get')->with(JobSerialExecutionService::class)->andReturn($serialService);
        $container->shouldReceive('get')->with(JobPipeFileStore::class)->andReturn($pipeFileStore);
        $container->shouldReceive('get')->with(DispatcherState::class)->andReturn($dispatcherState);
        $process = new class($container) extends JobDispatcherProcess {
            protected int $shutdownTimeout = 1;
        };
        ProcessManager::setRunning(false);

        $process->handle();

        self::assertFalse($dispatcherState->isAcceptingJobs());
    }

    public function testConstructionAndIsEnableDoNotResolveExecutionService(): void
    {
        $config = new Config();
        $config->setEnable(false);
        $container = m::mock(ContainerInterface::class);
        $container->shouldReceive('has')->andReturnFalse();
        $container->shouldReceive('get')->once()->with(Config::class)->andReturn($config);
        $container->shouldNotReceive('get')->with(JobSerialExecutionService::class);
        $container->shouldNotReceive('get')->with(JobPipeFileStore::class);
        $container->shouldNotReceive('get')->with(DispatcherState::class);
        $container->shouldNotReceive('get')->with(StdoutLoggerInterface::class);

        $process = new JobDispatcherProcess($container);

        self::assertFalse($process->isEnable(null));
    }

    public function testIsEnableReturnsFalseForCoroutineServer(): void
    {
        $config = new Config();
        $config->setEnable(true);
        $container = m::mock(ContainerInterface::class);
        $container->shouldReceive('has')->andReturnFalse();
        $container->shouldReceive('get')->once()->with(Config::class)->andReturn($config);

        $process = new JobDispatcherProcess($container);
        $coroutineServer = new CoroutineHttpServer('127.0.0.1', 0);

        try {
            self::assertFalse($process->isEnable($coroutineServer));
            self::assertTrue($process->isEnable(null));
        } finally {
            $coroutineServer->shutdown();
        }
    }

    public function testHandleSkipsMaxProcessLifetimeWhenNoDispatcherProcess(): void
    {
        $config = new Config();
        $config->setMaxProcessLifetime(1);
        $dispatcherState = new DispatcherState();
        $runtimeEnvironment = new class(null) extends RuntimeEnvironment {
            public function hasDispatcherProcess(): bool
            {
                return false;
            }
        };
        $container = m::mock(ContainerInterface::class);
        $container->shouldReceive('has')->with(RuntimeEnvironment::class)->andReturnTrue();
        $container->shouldReceive('has')->andReturnFalse();
        $container->shouldReceive('get')->with(Config::class)->andReturn($config);
        $container->shouldReceive('get')->with(RuntimeEnvironment::class)->andReturn($runtimeEnvironment);
        $container->shouldReceive('get')->with(DispatcherState::class)->andReturn($dispatcherState);
        $container->shouldNotReceive('get')->with(JobSerialExecutionService::class);
        $container->shouldNotReceive('get')->with(JobPipeFileStore::class);

        $process = new JobDispatcherProcess($container);
        ProcessManager::setRunning(false);

        $process->handle();

        self::assertTrue($dispatcherState->isAcceptingJobs());
    }
}
