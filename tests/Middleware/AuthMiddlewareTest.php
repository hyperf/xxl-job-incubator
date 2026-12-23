<?php

declare(strict_types=1);

namespace HyperfTest\XxlJob\Middleware;

use Hyperf\HttpServer\Contract\ResponseInterface as HttpResponse;
use Hyperf\XxlJob\Config;
use Hyperf\XxlJob\Context\JobContext;
use Hyperf\XxlJob\Middleware\AuthMiddleware;
use Mockery as m;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * @internal
 * @covers \Hyperf\XxlJob\Middleware\AuthMiddleware
 */
class AuthMiddlewareTest extends TestCase
{
    protected function tearDown(): void
    {
        m::close();
    }

    /**
     * 当未配置 access_token 时，应返回 500 拒绝请求（而非直接放行）.
     */
    public function testRejectsWhenTokenNotConfigured(): void
    {
        $config = new Config();
        $config->setAccessToken('');

        $jsonResponse = m::mock(ResponseInterface::class);
        $httpResponse = m::mock(HttpResponse::class);

        $container = m::mock(ContainerInterface::class);
        $request = m::mock(ServerRequestInterface::class);
        $handler = m::mock(RequestHandlerInterface::class);

        $httpResponse->shouldReceive('json')
            ->with(['code' => 500, 'msg' => 'The access token is not configured. Please configure xxl_job.access_token.'])
            ->once()
            ->andReturn($jsonResponse);

        $jsonResponse->shouldReceive('withStatus')
            ->with(500)
            ->once()
            ->andReturnSelf();

        $container->shouldReceive('get')
            ->with(HttpResponse::class)
            ->once()
            ->andReturn($httpResponse);

        // handler 不应被调用
        $handler->shouldNotReceive('handle');

        $middleware = new AuthMiddleware($container, $config);
        $result = $middleware->process($request, $handler);

        $this->assertSame($jsonResponse, $result);
    }

    /**
     * Token 匹配时应放行并注入 logId 到 JobContext.
     */
    public function testPassesWhenTokenMatches(): void
    {
        $config = new Config();
        $config->setAccessToken('secret-token');
        $config->setAppName('my-app');

        $container = m::mock(ContainerInterface::class);
        $request = m::mock(ServerRequestInterface::class);
        $handler = m::mock(RequestHandlerInterface::class);

        $request->shouldReceive('getHeaderLine')
            ->with('XXL-JOB-ACCESS-TOKEN')
            ->once()
            ->andReturn('secret-token');

        $request->shouldReceive('getHeaderLine')
            ->with('XXL-JOB-APPNAME')
            ->once()
            ->andReturn('my-app');

        $request->shouldReceive('getParsedBody')
            ->once()
            ->andReturn(['logId' => 12345]);

        $handler->shouldReceive('handle')->with($request)->once()->andReturn(
            m::mock(ResponseInterface::class)
        );

        $middleware = new AuthMiddleware($container, $config);
        $result = $middleware->process($request, $handler);

        $this->assertInstanceOf(ResponseInterface::class, $result);
    }

    /**
     * Token 不匹配时应返回 401.
     */
    public function testReturns401WhenTokenMismatch(): void
    {
        $config = new Config();
        $config->setAccessToken('secret-token');

        $jsonResponse = m::mock(ResponseInterface::class);
        $httpResponse = m::mock(HttpResponse::class);

        $container = m::mock(ContainerInterface::class);
        $request = m::mock(ServerRequestInterface::class);
        $handler = m::mock(RequestHandlerInterface::class);

        $request->shouldReceive('getHeaderLine')
            ->with('XXL-JOB-ACCESS-TOKEN')
            ->once()
            ->andReturn('wrong-token');

        $httpResponse->shouldReceive('json')
            ->with(['code' => 401, 'msg' => 'Invalid Access Token'])
            ->once()
            ->andReturn($jsonResponse);

        $jsonResponse->shouldReceive('withStatus')
            ->with(401)
            ->once()
            ->andReturnSelf();

        $container->shouldReceive('get')
            ->with(HttpResponse::class)
            ->once()
            ->andReturn($httpResponse);

        // handler 不应被调用
        $handler->shouldNotReceive('handle');

        $middleware = new AuthMiddleware($container, $config);
        $result = $middleware->process($request, $handler);

        $this->assertSame($jsonResponse, $result);
    }

    /**
     * 请求头中缺少 token 时返回 401.
     */
    public function testReturns401WhenTokenMissing(): void
    {
        $config = new Config();
        $config->setAccessToken('secret-token');

        $jsonResponse = m::mock(ResponseInterface::class);
        $httpResponse = m::mock(HttpResponse::class);

        $container = m::mock(ContainerInterface::class);
        $request = m::mock(ServerRequestInterface::class);
        $handler = m::mock(RequestHandlerInterface::class);

        $request->shouldReceive('getHeaderLine')
            ->with('XXL-JOB-ACCESS-TOKEN')
            ->once()
            ->andReturn('');

        $httpResponse->shouldReceive('json')
            ->with(['code' => 401, 'msg' => 'Invalid Access Token'])
            ->once()
            ->andReturn($jsonResponse);

        $jsonResponse->shouldReceive('withStatus')
            ->with(401)
            ->once()
            ->andReturnSelf();

        $container->shouldReceive('get')
            ->with(HttpResponse::class)
            ->once()
            ->andReturn($httpResponse);

        $handler->shouldNotReceive('handle');

        $middleware = new AuthMiddleware($container, $config);
        $result = $middleware->process($request, $handler);

        $this->assertSame($jsonResponse, $result);
    }

    /**
     * 请求体缺少 logId 时，应安全处理（传入 null）.
     */
    public function testHandlesMissingLogIdGracefully(): void
    {
        $config = new Config();
        $config->setAccessToken('secret-token');
        $config->setAppName('my-app');

        $container = m::mock(ContainerInterface::class);
        $request = m::mock(ServerRequestInterface::class);
        $handler = m::mock(RequestHandlerInterface::class);

        $request->shouldReceive('getHeaderLine')
            ->with('XXL-JOB-ACCESS-TOKEN')
            ->once()
            ->andReturn('secret-token');

        $request->shouldReceive('getHeaderLine')
            ->with('XXL-JOB-APPNAME')
            ->once()
            ->andReturn('my-app');

        $request->shouldReceive('getParsedBody')
            ->once()
            ->andReturn([]); // 无 logId 键

        $handler->shouldReceive('handle')->with($request)->once()->andReturn(
            m::mock(ResponseInterface::class)
        );

        $middleware = new AuthMiddleware($container, $config);
        $result = $middleware->process($request, $handler);

        $this->assertInstanceOf(ResponseInterface::class, $result);
    }

    /**
     * 3.5.0 调度中心必带 appname，缺失应拒绝.
     */
    public function testReturns401WhenAppNameMissing(): void
    {
        $config = new Config();
        $config->setAccessToken('secret-token');

        $jsonResponse = m::mock(ResponseInterface::class);
        $httpResponse = m::mock(HttpResponse::class);
        $container = m::mock(ContainerInterface::class);
        $request = m::mock(ServerRequestInterface::class);
        $handler = m::mock(RequestHandlerInterface::class);

        $request->shouldReceive('getHeaderLine')->with('XXL-JOB-ACCESS-TOKEN')->once()->andReturn('secret-token');
        $request->shouldReceive('getHeaderLine')->with('XXL-JOB-APPNAME')->once()->andReturn('');

        $httpResponse->shouldReceive('json')
            ->with(['code' => 401, 'msg' => 'Missing XXL-JOB-APPNAME header'])
            ->once()
            ->andReturn($jsonResponse);
        $jsonResponse->shouldReceive('withStatus')->with(401)->once()->andReturnSelf();
        $container->shouldReceive('get')->with(HttpResponse::class)->once()->andReturn($httpResponse);
        $handler->shouldNotReceive('handle');

        $middleware = new AuthMiddleware($container, $config);
        $result = $middleware->process($request, $handler);

        $this->assertSame($jsonResponse, $result);
    }

    public function testReturns401WhenAppNameMismatch(): void
    {
        $config = new Config();
        $config->setAccessToken('secret-token');
        $config->setAppName('my-app');

        $jsonResponse = m::mock(ResponseInterface::class);
        $httpResponse = m::mock(HttpResponse::class);
        $container = m::mock(ContainerInterface::class);
        $request = m::mock(ServerRequestInterface::class);
        $handler = m::mock(RequestHandlerInterface::class);

        $request->shouldReceive('getHeaderLine')->with('XXL-JOB-ACCESS-TOKEN')->once()->andReturn('secret-token');
        $request->shouldReceive('getHeaderLine')->with('XXL-JOB-APPNAME')->once()->andReturn('other-app');

        $httpResponse->shouldReceive('json')
            ->with(['code' => 401, 'msg' => 'Invalid App Name'])
            ->once()
            ->andReturn($jsonResponse);
        $jsonResponse->shouldReceive('withStatus')->with(401)->once()->andReturnSelf();
        $container->shouldReceive('get')->with(HttpResponse::class)->once()->andReturn($httpResponse);
        $handler->shouldNotReceive('handle');

        $middleware = new AuthMiddleware($container, $config);
        $result = $middleware->process($request, $handler);

        $this->assertSame($jsonResponse, $result);
    }

    public function testReturns500WhenAppNameNotConfiguredButHeaderProvided(): void
    {
        $config = new Config();
        $config->setAccessToken('secret-token');

        $jsonResponse = m::mock(ResponseInterface::class);
        $httpResponse = m::mock(HttpResponse::class);
        $container = m::mock(ContainerInterface::class);
        $request = m::mock(ServerRequestInterface::class);
        $handler = m::mock(RequestHandlerInterface::class);

        $request->shouldReceive('getHeaderLine')->with('XXL-JOB-ACCESS-TOKEN')->once()->andReturn('secret-token');
        $request->shouldReceive('getHeaderLine')->with('XXL-JOB-APPNAME')->once()->andReturn('my-app');

        $httpResponse->shouldReceive('json')
            ->with(['code' => 500, 'msg' => 'The app name is not configured. Please configure xxl_job.app_name.'])
            ->once()
            ->andReturn($jsonResponse);
        $jsonResponse->shouldReceive('withStatus')->with(500)->once()->andReturnSelf();
        $container->shouldReceive('get')->with(HttpResponse::class)->once()->andReturn($httpResponse);
        $handler->shouldNotReceive('handle');

        $middleware = new AuthMiddleware($container, $config);
        $result = $middleware->process($request, $handler);

        $this->assertSame($jsonResponse, $result);
    }

    public function testHandlesNonIntegerLogIdAndNonArrayBodyGracefully(): void
    {
        $config = new Config();
        $config->setAccessToken('secret-token');
        $config->setAppName('my-app');
        $container = m::mock(ContainerInterface::class);
        $middleware = new AuthMiddleware($container, $config);

        foreach ([
            [['logId' => '9876'], 9876],
            [['logId' => ['bad']], null],
            [null, null],
        ] as [$body, $expectedLogId]) {
            $request = m::mock(ServerRequestInterface::class);
            $handler = m::mock(RequestHandlerInterface::class);
            $request->shouldReceive('getHeaderLine')->with('XXL-JOB-ACCESS-TOKEN')->once()->andReturn('secret-token');
            $request->shouldReceive('getHeaderLine')->with('XXL-JOB-APPNAME')->once()->andReturn('my-app');
            $request->shouldReceive('getParsedBody')->once()->andReturn($body);
            $handler->shouldReceive('handle')->with($request)->once()->andReturn(m::mock(ResponseInterface::class));

            $middleware->process($request, $handler);
            self::assertSame($expectedLogId, JobContext::getJobLogId());
        }
    }
}
