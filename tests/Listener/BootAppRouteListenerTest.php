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
use Hyperf\XxlJob\Listener\BootAppRouteListener;
use HyperfTest\XxlJob\BarJobClass;
use Mockery as m;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;

/**
 * @internal
 * @coversNothing
 */
class BootAppRouteListenerTest extends TestCase
{
    protected function tearDown(): void
    {
        m::close();
        AnnotationCollector::clear();
    }

    public function testInitAnnotationRouteWithMethodBean()
    {
        $container = m::mock(ContainerInterface::class);
        $container->shouldReceive('get')->with(Config::class)->andReturn(new Config());
        $container->shouldReceive('get')->with(XxlJobRoute::class)->andReturn(m::mock(XxlJobRoute::class));
        $container->shouldReceive('get')->with(DispatcherFactory::class)->andReturn(m::mock(DispatcherFactory::class));
        $container->shouldReceive('get')->with(ConfigInterface::class)->andReturn(m::mock(ConfigInterface::class));
        $jobHandlerManager = new JobHandlerManager();
        $container->shouldReceive('get')->with(JobHandlerManager::class)->andReturn($jobHandlerManager);
        $container->shouldReceive('get')->with(StdoutLoggerInterface::class)->andReturn(m::mock(StdoutLoggerInterface::class));
        // 类级注解不应在 BootApplication 阶段提前实例化 Handler
        $container->shouldNotReceive('get')->with(BarJobClass::class);

        $listener = new BootAppRouteListener($container);
        $listener = new ClassInvoker($listener);

        // Method mode with init and destroy
        AnnotationCollector::collectMethod('Foo', 'fooDemo1', XxlJob::class, new XxlJob('foo-method-1', 'init', 'destroy'));
        // Method mode without init and destroy
        AnnotationCollector::collectMethod('Foo', 'fooDemo2', XxlJob::class, new XxlJob('foo-method-2', '', ''));
        // Class moed
        AnnotationCollector::collectClass(BarJobClass::class, XxlJob::class, new XxlJob('bar-job-class-1', '', ''));

        $listener->initAnnotationRoute();

        // Method mode with init and destroy
        $jobHandlerDefinition = $jobHandlerManager->getJobHandlers('foo-method-1');
        $this->assertSame('Foo', $jobHandlerDefinition->getClass());
        $this->assertSame('fooDemo1', $jobHandlerDefinition->getMethod());
        $this->assertSame('init', $jobHandlerDefinition->getInit());
        $this->assertSame('destroy', $jobHandlerDefinition->getDestroy());

        // Method mode without init and destroy
        $jobHandlerDefinition = $jobHandlerManager->getJobHandlers('foo-method-2');
        $this->assertSame('Foo', $jobHandlerDefinition->getClass());
        $this->assertSame('fooDemo2', $jobHandlerDefinition->getMethod());
        $this->assertSame('', $jobHandlerDefinition->getInit());
        $this->assertSame('', $jobHandlerDefinition->getDestroy());

        // Class moed
        $jobHandlerDefinition = $jobHandlerManager->getJobHandlers('bar-job-class-1');
        $this->assertSame(BarJobClass::class, $jobHandlerDefinition->getClass());
        $this->assertSame('execute', $jobHandlerDefinition->getMethod());
        $this->assertSame('init', $jobHandlerDefinition->getInit());
        $this->assertSame('destroy', $jobHandlerDefinition->getDestroy());
    }

    public function testDisabledExecutorSkipsAnnotationHandlers(): void
    {
        $config = new Config();
        $config->setEnable(false);
        $jobHandlerManager = new JobHandlerManager();
        $container = m::mock(ContainerInterface::class);
        $container->shouldReceive('get')->with(Config::class)->andReturn($config);
        $container->shouldReceive('get')->with(XxlJobRoute::class)->andReturn(m::mock(XxlJobRoute::class));
        $container->shouldReceive('get')->with(DispatcherFactory::class)->andReturn(m::mock(DispatcherFactory::class));
        $container->shouldReceive('get')->with(ConfigInterface::class)->andReturn(m::mock(ConfigInterface::class));
        $container->shouldReceive('get')->with(JobHandlerManager::class)->andReturn($jobHandlerManager);
        $container->shouldReceive('get')->with(StdoutLoggerInterface::class)->andReturn(m::mock(StdoutLoggerInterface::class));
        // 禁用时不允许实例化类级 Handler，其构造依赖可能尚未就绪
        $container->shouldNotReceive('get')->with(BarJobClass::class);
        AnnotationCollector::collectMethod('Foo', 'disabledMethod', XxlJob::class, new XxlJob('disabled-method'));
        AnnotationCollector::collectClass(BarJobClass::class, XxlJob::class, new XxlJob('disabled-class'));
        $listener = new BootAppRouteListener($container);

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
        $container->shouldReceive('get')->with(Config::class)->andReturn($config);
        $container->shouldReceive('get')->with(XxlJobRoute::class)->andReturn($route);
        $container->shouldReceive('get')->with(DispatcherFactory::class)->andReturn($dispatcherFactory);
        $container->shouldReceive('get')->with(ConfigInterface::class)->andReturn($hyperfConfig);
        $container->shouldReceive('get')->with(JobHandlerManager::class)->andReturn(new JobHandlerManager());
        $container->shouldReceive('get')->with(StdoutLoggerInterface::class)->andReturn($logger);

        $listener = new BootAppRouteListener($container);
        $listener->process(new BootApplication());

        self::assertSame('http://10.0.0.8:19501/php-xxl-job/', $config->getClientUrl());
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
        $container->shouldReceive('get')->with(Config::class)->andReturn($config);
        $container->shouldReceive('get')->with(XxlJobRoute::class)->andReturn($route);
        $container->shouldReceive('get')->with(DispatcherFactory::class)->andReturn($dispatcherFactory);
        $container->shouldReceive('get')->with(ConfigInterface::class)->andReturn($hyperfConfig);
        $container->shouldReceive('get')->with(JobHandlerManager::class)->andReturn(new JobHandlerManager());
        $container->shouldReceive('get')->with(StdoutLoggerInterface::class)->andReturn($logger);

        $listener = new BootAppRouteListener($container);
        $listener->process(new BootApplication());

        self::assertSame('http://192.168.1.20:8088/php-xxl-job/', $config->getClientUrl());
    }

    public function testProcessHandlesMissingServersConfigGracefully(): void
    {
        $config = new Config();
        $config->setEnable(true);

        $hyperfConfig = m::mock(ConfigInterface::class);
        $hyperfConfig->shouldReceive('get')->with('server.servers')->andReturn(null);

        $logger = m::mock(StdoutLoggerInterface::class);
        $logger->shouldReceive('warning')->once();

        $container = m::mock(ContainerInterface::class);
        $container->shouldReceive('get')->with(Config::class)->andReturn($config);
        $container->shouldReceive('get')->with(XxlJobRoute::class)->andReturn(m::mock(XxlJobRoute::class));
        $container->shouldReceive('get')->with(DispatcherFactory::class)->andReturn(m::mock(DispatcherFactory::class));
        $container->shouldReceive('get')->with(ConfigInterface::class)->andReturn($hyperfConfig);
        $container->shouldReceive('get')->with(JobHandlerManager::class)->andReturn(new JobHandlerManager());
        $container->shouldReceive('get')->with(StdoutLoggerInterface::class)->andReturn($logger);

        $listener = new BootAppRouteListener($container);
        $listener->process(new BootApplication());

        self::assertFalse($config->isEnable());
    }
}
