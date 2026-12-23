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
use Hyperf\XxlJob\Runtime\ExecutorState;
use Mockery as m;
use PHPUnit\Framework\TestCase;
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
        $listener = new OnShutdownListener(
            m::mock(StdoutLoggerInterface::class),
            new Config(),
            m::mock(ApiRequest::class),
            new ExecutorState(),
        );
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

        $apiRequest = m::mock(ApiRequest::class);
        $apiRequest->shouldNotReceive('registryRemove');

        $listener = new OnShutdownListener($logger, $config, $apiRequest, new ExecutorState());
        $listener->process(new OnShutdown(m::mock(Server::class)));
        $this->addToAssertionCount(1);
    }

    public function testProcessOnlyOnce(): void
    {
        $logger = m::mock(StdoutLoggerInterface::class);
        $logger->shouldReceive('info')->once();

        $config = new Config();
        $config->setEnable(true);
        $config->setAppName('test-app');

        $state = new ExecutorState();
        $state->setClientUrl('http://localhost:9501/test');

        $apiRequest = m::mock(ApiRequest::class);
        $apiRequest->shouldReceive('registryRemove')->once()->with('test-app', 'http://localhost:9501/test')->andReturn(new Response(200, [], '{"code":200}'));

        $listener = new OnShutdownListener($logger, $config, $apiRequest, $state);
        $listener->process(new OnShutdown(m::mock(Server::class)));
        $listener->process(new OnShutdown(m::mock(Server::class)));
        $this->addToAssertionCount(1);
    }

    public function testProcessWhenRemoveFails(): void
    {
        $logger = m::mock(StdoutLoggerInterface::class);
        $logger->shouldReceive('error')->once();

        $config = new Config();
        $config->setEnable(true);
        $config->setAppName('test-app');
        $config->setClientUrl('http://localhost:9501/test');

        $apiRequest = m::mock(ApiRequest::class, [$config])->makePartial();
        $apiRequest->shouldReceive('request')->once()->andReturn(new Response(500, [], 'server error'));

        $listener = new OnShutdownListener($logger, $config, $apiRequest, new ExecutorState());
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

        $apiRequest = m::mock(ApiRequest::class, [$config])->makePartial();
        $apiRequest->shouldReceive('request')
            ->once()
            ->andReturn(new Response(200, [], '{"code":500,"msg":"token invalid"}'));

        $listener = new OnShutdownListener($logger, $config, $apiRequest, new ExecutorState());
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

        $listener = new OnShutdownListener($logger, $config, $apiRequest, new ExecutorState());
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

        $apiRequest = m::mock(ApiRequest::class, [$config])->makePartial();
        $apiRequest->shouldReceive('request')
            ->once()
            ->andReturn(new Response(200, [], ''));

        $listener = new OnShutdownListener($logger, $config, $apiRequest, new ExecutorState());
        $listener->process(new OnShutdown(m::mock(Server::class)));
        $this->addToAssertionCount(1);
    }
}
