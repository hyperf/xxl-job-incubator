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
use Hyperf\Framework\Event\OnShutdown;
use Hyperf\Server\Event\CoroutineServerStop;
use Hyperf\XxlJob\Api\ApiRequest;
use Hyperf\XxlJob\Config;
use Hyperf\XxlJob\Listener\OnShutdownListener;
use Mockery as m;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Http\Message\ResponseInterface;
use RuntimeException;
use Swoole\Server;

/**
 * @internal
 * @covers \Hyperf\XxlJob\Listener\OnShutdownListener
 */
class OnShutdownListenerTest extends TestCase
{
    protected function tearDown(): void
    {
        m::close();
    }

    public function testListenReturnsCorrectEvents(): void
    {
        $container = m::mock(ContainerInterface::class);
        $container->shouldReceive('get')->with(StdoutLoggerInterface::class)->andReturn(m::mock(StdoutLoggerInterface::class));
        $container->shouldReceive('get')->with(Config::class)->andReturn(new Config());

        $listener = new OnShutdownListener($container);
        $events = $listener->listen();

        $this->assertContains(OnShutdown::class, $events);
        $this->assertContains(CoroutineServerStop::class, $events);
    }

    public function testProcessWhenDisabled(): void
    {
        $config = new Config();
        $config->setEnable(false);

        $logger = m::mock(StdoutLoggerInterface::class);
        $logger->shouldNotReceive('info');
        $logger->shouldNotReceive('error');

        $container = m::mock(ContainerInterface::class);
        $container->shouldReceive('get')->with(StdoutLoggerInterface::class)->andReturn($logger);
        $container->shouldReceive('get')->with(Config::class)->andReturn($config);

        $listener = new OnShutdownListener($container);

        // 不应抛出异常，不应尝试注销
        $listener->process(new OnShutdown(m::mock(Server::class)));
        $this->addToAssertionCount(1);
    }

    public function testProcessOnlyOnce(): void
    {
        $logger = m::mock(StdoutLoggerInterface::class);

        $config = new Config();
        $config->setEnable(true);
        $config->setAppName('test-app');
        $config->setClientUrl('http://localhost:9501/test');

        $response = new Response(200, [], '{"code":200}');

        $apiRequest = m::mock(ApiRequest::class);
        // 注销只应被调用一次
        $apiRequest->shouldReceive('registryRemove')->once()->andReturn($response);

        $container = m::mock(ContainerInterface::class);
        $container->shouldReceive('get')->with(StdoutLoggerInterface::class)->andReturn($logger);
        $container->shouldReceive('get')->with(Config::class)->andReturn($config);
        $container->shouldReceive('get')->with(ApiRequest::class)->andReturn($apiRequest);

        $logger->shouldReceive('info')->once();

        $listener = new OnShutdownListener($container);

        // 第一次调用
        $listener->process(new OnShutdown(m::mock(Server::class)));
        // 第二次调用应被 $this->processed 守卫跳过
        $listener->process(new OnShutdown(m::mock(Server::class)));
        $this->addToAssertionCount(1);
    }

    public function testProcessWhenRemoveFails(): void
    {
        $logger = m::mock(StdoutLoggerInterface::class);

        $config = new Config();
        $config->setEnable(true);
        $config->setAppName('test-app');
        $config->setClientUrl('http://localhost:9501/test');

        $response = m::mock(ResponseInterface::class);
        $response->shouldReceive('getStatusCode')->andReturn(500);

        $apiRequest = m::mock(ApiRequest::class);
        $apiRequest->shouldReceive('registryRemove')->once()->andReturn($response);

        $container = m::mock(ContainerInterface::class);
        $container->shouldReceive('get')->with(StdoutLoggerInterface::class)->andReturn($logger);
        $container->shouldReceive('get')->with(Config::class)->andReturn($config);
        $container->shouldReceive('get')->with(ApiRequest::class)->andReturn($apiRequest);

        $logger->shouldReceive('error')->once();

        $listener = new OnShutdownListener($container);
        $listener->process(new OnShutdown(m::mock(Server::class)));
        $this->addToAssertionCount(1);
    }

    public function testProcessLogsErrorWhenBusinessCodeIsNot200(): void
    {
        $logger = m::mock(StdoutLoggerInterface::class);
        $logger->shouldReceive('error')->once();
        $logger->shouldNotReceive('info');

        $config = new Config();
        $config->setEnable(true);
        $config->setAppName('test-app');
        $config->setClientUrl('http://localhost:9501/test');

        $apiRequest = m::mock(ApiRequest::class);
        $apiRequest->shouldReceive('registryRemove')
            ->once()
            ->andReturn(new Response(200, [], '{"code":500,"msg":"token invalid"}'));

        $container = m::mock(ContainerInterface::class);
        $container->shouldReceive('get')->with(StdoutLoggerInterface::class)->andReturn($logger);
        $container->shouldReceive('get')->with(Config::class)->andReturn($config);
        $container->shouldReceive('get')->with(ApiRequest::class)->andReturn($apiRequest);

        $listener = new OnShutdownListener($container);
        $listener->process(new OnShutdown(m::mock(Server::class)));
        $this->addToAssertionCount(1);
    }

    public function testProcessCatchesNetworkExceptionDuringShutdown(): void
    {
        $logger = m::mock(StdoutLoggerInterface::class);
        $logger->shouldReceive('error')->once()->with(m::pattern('/admin unreachable/'));

        $config = new Config();
        $config->setEnable(true);
        $config->setAppName('test-app');
        $config->setClientUrl('http://localhost:9501/test');

        $apiRequest = m::mock(ApiRequest::class);
        $apiRequest->shouldReceive('registryRemove')
            ->once()
            ->andThrow(new RuntimeException('admin unreachable'));

        $container = m::mock(ContainerInterface::class);
        $container->shouldReceive('get')->with(StdoutLoggerInterface::class)->andReturn($logger);
        $container->shouldReceive('get')->with(Config::class)->andReturn($config);
        $container->shouldReceive('get')->with(ApiRequest::class)->andReturn($apiRequest);

        $listener = new OnShutdownListener($container);
        $listener->process(new OnShutdown(m::mock(Server::class)));
        $this->addToAssertionCount(1);
    }

    public function testProcessLogsErrorWhenResponseBodyIsEmpty(): void
    {
        $logger = m::mock(StdoutLoggerInterface::class);
        $logger->shouldReceive('error')->once();
        $logger->shouldNotReceive('info');

        $config = new Config();
        $config->setEnable(true);
        $config->setAppName('test-app');
        $config->setClientUrl('http://localhost:9501/test');

        $apiRequest = m::mock(ApiRequest::class);
        $apiRequest->shouldReceive('registryRemove')
            ->once()
            ->andReturn(new Response(200, [], ''));

        $container = m::mock(ContainerInterface::class);
        $container->shouldReceive('get')->with(StdoutLoggerInterface::class)->andReturn($logger);
        $container->shouldReceive('get')->with(Config::class)->andReturn($config);
        $container->shouldReceive('get')->with(ApiRequest::class)->andReturn($apiRequest);

        $listener = new OnShutdownListener($container);
        $listener->process(new OnShutdown(m::mock(Server::class)));
        $this->addToAssertionCount(1);
    }
}
