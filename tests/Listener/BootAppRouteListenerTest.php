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

use Hyperf\Contract\ConfigInterface;
use Hyperf\Contract\StdoutLoggerInterface;
use Hyperf\Di\Annotation\AnnotationCollector;
use Hyperf\Framework\Event\BootApplication;
use Hyperf\HttpServer\Router\DispatcherFactory;
use Hyperf\HttpServer\Router\RouteCollector;
use Hyperf\Server\ServerInterface;
use Hyperf\Support\Reflection\ClassInvoker;
use Hyperf\XxlJob\Annotation\XxlJob;
use Hyperf\XxlJob\Config;
use Hyperf\XxlJob\Dispatcher\XxlJobRoute;
use Hyperf\XxlJob\Handler\JobHandlerManager;
use Hyperf\XxlJob\Infrastructure\Engine\RuntimeEnvironment;
use Hyperf\XxlJob\Listener\BootAppRouteListener;
use Hyperf\XxlJob\Runtime\ExecutorState;
use HyperfTest\XxlJob\BarJobClass;
use Mockery as m;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;

/**
 * @internal
 * @covers \Hyperf\XxlJob\Listener\BootAppRouteListener
 */
class BootAppRouteListenerTest extends TestCase
{
    protected function tearDown(): void
    {
        m::close();
        AnnotationCollector::clear();
    }

    public function testResolveExecutionModePrecedence(): void
    {
        $config = new Config();
        $env = new class(null) extends RuntimeEnvironment {
            public function defaultExecutionMode(): string
            {
                return XxlJob::PROCESS;
            }
        };
        $listener = new BootAppRouteListener(
            new JobHandlerManager(),
            m::mock(ConfigInterface::class),
            m::mock(StdoutLoggerInterface::class),
            m::mock(DispatcherFactory::class),
            m::mock(XxlJobRoute::class),
            $config,
            $env,
            new ExecutorState(),
            m::mock(ContainerInterface::class),
        );
        $invoker = new ClassInvoker($listener);

        $config->setExecutionMode(XxlJob::COROUTINE);
        self::assertSame(XxlJob::PROCESS, $invoker->resolveExecutionMode(new XxlJob('demo', executionMode: XxlJob::PROCESS)));
        self::assertSame(XxlJob::COROUTINE, $invoker->resolveExecutionMode(new XxlJob('demo')));

        $config->setExecutionMode('');
        self::assertSame(XxlJob::PROCESS, $invoker->resolveExecutionMode(new XxlJob('demo')));

        $config->setExecutionMode('invalid');
        self::assertSame(XxlJob::PROCESS, $invoker->resolveExecutionMode(new XxlJob('demo')));
    }

    public function testInitAnnotationRouteWithMethodBean(): void
    {
        $jobHandlerManager = new JobHandlerManager();
        $container = m::mock(ContainerInterface::class);
        $container->shouldNotReceive('get')->with(BarJobClass::class);

        $listener = new BootAppRouteListener(
            $jobHandlerManager,
            m::mock(ConfigInterface::class),
            m::mock(StdoutLoggerInterface::class),
            m::mock(DispatcherFactory::class),
            m::mock(XxlJobRoute::class),
            new Config(),
            new RuntimeEnvironment(null),
            new ExecutorState(),
            $container,
        );
        $invoker = new ClassInvoker($listener);

        AnnotationCollector::collectMethod('Foo', 'fooDemo1', XxlJob::class, new XxlJob('foo-method-1', 'init', 'destroy'));
        AnnotationCollector::collectMethod('Foo', 'fooDemo2', XxlJob::class, new XxlJob('foo-method-2', '', ''));
        AnnotationCollector::collectClass(BarJobClass::class, XxlJob::class, new XxlJob('bar-job-class-1', '', ''));

        $invoker->initAnnotationRoute();

        $def1 = $jobHandlerManager->getJobHandlers('foo-method-1');
        $this->assertSame('Foo', $def1->getClass());
        $this->assertSame('fooDemo1', $def1->getMethod());
        $this->assertSame('init', $def1->getInit());
        $this->assertSame('destroy', $def1->getDestroy());

        $def2 = $jobHandlerManager->getJobHandlers('foo-method-2');
        $this->assertSame('Foo', $def2->getClass());
        $this->assertSame('fooDemo2', $def2->getMethod());

        $def3 = $jobHandlerManager->getJobHandlers('bar-job-class-1');
        $this->assertSame(BarJobClass::class, $def3->getClass());
        $this->assertSame('execute', $def3->getMethod());
    }

    public function testDisabledExecutorSkipsAnnotationHandlers(): void
    {
        $config = new Config();
        $config->setEnable(false);
        $jobHandlerManager = new JobHandlerManager();
        $container = m::mock(ContainerInterface::class);
        $container->shouldNotReceive('get')->with(BarJobClass::class);
        AnnotationCollector::collectMethod('Foo', 'disabledMethod', XxlJob::class, new XxlJob('disabled-method'));
        AnnotationCollector::collectClass(BarJobClass::class, XxlJob::class, new XxlJob('disabled-class'));

        $listener = new BootAppRouteListener(
            $jobHandlerManager,
            m::mock(ConfigInterface::class),
            m::mock(StdoutLoggerInterface::class),
            m::mock(DispatcherFactory::class),
            m::mock(XxlJobRoute::class),
            $config,
            new RuntimeEnvironment(null),
            new ExecutorState(),
            $container,
        );

        $listener->process(new BootApplication());

        self::assertNull($jobHandlerManager->getJobHandlers('disabled-method'));
        self::assertNull($jobHandlerManager->getJobHandlers('disabled-class'));
    }

    public function testProcessPreservesExplicitPortWhenHostAutoDetected(): void
    {
        $config = new Config();
        $config->setEnable(true);
        $config->setExecutorServerHost('');
        $config->setExecutorServerPort(19501);
        $config->setExecutorServerPrefixUrl('php-xxl-job');

        $hyperfConfig = m::mock(ConfigInterface::class);
        $hyperfConfig->shouldReceive('get')->with('server.servers')->andReturn([
            ['name' => 'http', 'type' => ServerInterface::SERVER_HTTP, 'host' => '10.0.0.8', 'port' => 9501],
        ]);
        $hyperfConfig->shouldReceive('get')->with('xxl_job.executor_server.port')->andReturn(19501);

        $router = m::mock(RouteCollector::class);
        $dispatcherFactory = m::mock(DispatcherFactory::class);
        $dispatcherFactory->shouldReceive('getRouter')->with('http')->andReturn($router);

        $route = m::mock(XxlJobRoute::class);
        $route->shouldReceive('add')->once()->with($router, 'php-xxl-job/');

        $logger = m::mock(StdoutLoggerInterface::class);
        $logger->shouldReceive('debug')->once();

        $container = m::mock(ContainerInterface::class);
        $container->shouldReceive('has')->andReturnFalse();

        $state = new ExecutorState();
        $listener = new BootAppRouteListener(
            new JobHandlerManager(),
            $hyperfConfig,
            $logger,
            $dispatcherFactory,
            $route,
            $config,
            new RuntimeEnvironment(null),
            $state,
            $container,
        );
        $listener->process(new BootApplication());

        self::assertSame('http://10.0.0.8:19501/php-xxl-job/', $state->getClientUrl());
        self::assertSame('', $config->getClientUrl());
    }

    public function testProcessFallsBackToServerPortWhenOnlyHostConfigured(): void
    {
        $config = new Config();
        $config->setEnable(true);
        $config->setExecutorServerHost('192.168.1.20');
        $config->setExecutorServerPort(9501);
        $config->setExecutorServerPrefixUrl('php-xxl-job');

        $hyperfConfig = m::mock(ConfigInterface::class);
        $hyperfConfig->shouldReceive('get')->with('server.servers')->andReturn([
            ['name' => 'http', 'type' => ServerInterface::SERVER_HTTP, 'host' => '0.0.0.0', 'port' => 8088],
        ]);
        $hyperfConfig->shouldReceive('get')->with('xxl_job.executor_server.port')->andReturn(null);

        $router = m::mock(RouteCollector::class);
        $dispatcherFactory = m::mock(DispatcherFactory::class);
        $dispatcherFactory->shouldReceive('getRouter')->with('http')->andReturn($router);

        $route = m::mock(XxlJobRoute::class);
        $route->shouldReceive('add')->once()->with($router, 'php-xxl-job/');

        $logger = m::mock(StdoutLoggerInterface::class);
        $logger->shouldReceive('debug')->once();

        $container = m::mock(ContainerInterface::class);
        $container->shouldReceive('has')->andReturnFalse();

        $state = new ExecutorState();
        $listener = new BootAppRouteListener(
            new JobHandlerManager(),
            $hyperfConfig,
            $logger,
            $dispatcherFactory,
            $route,
            $config,
            new RuntimeEnvironment(null),
            $state,
            $container,
        );
        $listener->process(new BootApplication());

        self::assertSame('http://192.168.1.20:8088/php-xxl-job/', $state->getClientUrl());
    }

    public function testProcessHandlesMissingServersConfigGracefully(): void
    {
        $config = new Config();
        $config->setEnable(true);

        $hyperfConfig = m::mock(ConfigInterface::class);
        $hyperfConfig->shouldReceive('get')->with('server.servers')->andReturn(null);

        $logger = m::mock(StdoutLoggerInterface::class);
        $logger->shouldReceive('warning')->once();

        $state = new ExecutorState();
        $listener = new BootAppRouteListener(
            new JobHandlerManager(),
            $hyperfConfig,
            $logger,
            m::mock(DispatcherFactory::class),
            m::mock(XxlJobRoute::class),
            $config,
            new RuntimeEnvironment(null),
            $state,
            m::mock(ContainerInterface::class),
        );
        $listener->process(new BootApplication());

        self::assertTrue($config->isEnable());
        self::assertFalse($state->isHttpServiceReady());
        self::assertFalse($state->isEnabled($config));
    }
}
