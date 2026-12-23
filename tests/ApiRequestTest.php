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

namespace HyperfTest\XxlJob;

use GuzzleHttp\Client;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use GuzzleHttp\RequestOptions;
use Hyperf\XxlJob\Api\ApiRequest;
use Hyperf\XxlJob\Config;
use Hyperf\XxlJob\Exception\XxlJobException;
use Mockery as m;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;

/**
 * @internal
 * @covers \Hyperf\XxlJob\Api\ApiRequest
 */
class ApiRequestTest extends TestCase
{
    protected function tearDown(): void
    {
        m::close();
    }

    public function testRegistryBuildsCorrectPayload(): void
    {
        $config = new Config();
        $config->setBaseUri('http://admin.test:8080');
        $config->setServerUrlPath('/xxl-job-admin');
        $config->setAccessToken('test-token');

        // Use a partial mock to verify request() is called with correct params
        $apiRequest = m::mock(ApiRequest::class, [$config])->makePartial();
        $apiRequest->shouldReceive('request')
            ->with('POST', '/api/registry', m::on(function ($options) {
                $body = $options[RequestOptions::JSON];
                return $body['registryGroup'] === 'EXECUTOR'
                    && $body['registryKey'] === 'my-app'
                    && $body['registryValue'] === 'http://localhost:9501/my-executor';
            }))
            ->once()
            ->andReturn(new Response(200, [], '{"code":200}'));

        $apiRequest->registry('my-app', 'http://localhost:9501/my-executor');
        $this->addToAssertionCount(1);
    }

    public function testRegistryRemoveBuildsCorrectPayload(): void
    {
        $config = new Config();
        $config->setBaseUri('http://admin.test:8080');
        $config->setServerUrlPath('/xxl-job-admin');

        $apiRequest = m::mock(ApiRequest::class, [$config])->makePartial();
        $apiRequest->shouldReceive('request')
            ->with('POST', '/api/registryRemove', m::on(function ($options) {
                $body = $options[RequestOptions::JSON];
                return $body['registryGroup'] === 'EXECUTOR';
            }))
            ->once()
            ->andReturn(new Response(200, [], '{"code":200}'));

        $apiRequest->registryRemove('my-app', 'http://localhost/my');
        $this->addToAssertionCount(1);
    }

    public function testCallbackBuildsCorrectPayload(): void
    {
        $config = new Config();
        $config->setBaseUri('http://admin.test:8080');
        $config->setServerUrlPath('/xxl-job-admin');

        $apiRequest = m::mock(ApiRequest::class, [$config])->makePartial();
        $apiRequest->shouldReceive('request')
            ->with('POST', '/api/callback', m::on(function ($options) {
                $body = $options[RequestOptions::JSON];
                $item = $body['callbackList'][0];
                return $item['logId'] === 999
                    && $item['logDateTime'] === 20240101120000
                    && $item['handleCode'] === 500
                    && $item['handleMsg'] === 'Something went wrong'
                    && ! isset($item['executeResult']);
            }))
            ->once()
            ->andReturn(new Response(200, [], '{"code":200}'));

        $apiRequest->callback(999, 20240101120000, 500, 'Something went wrong');
        $this->addToAssertionCount(1);
    }

    public function testCallbackDefaultHandleCode(): void
    {
        $config = new Config();
        $config->setBaseUri('http://admin.test:8080');
        $config->setServerUrlPath('/xxl-job-admin');

        $apiRequest = m::mock(ApiRequest::class, [$config])->makePartial();
        $apiRequest->shouldReceive('request')
            ->with('POST', '/api/callback', m::on(function ($options) {
                $body = $options[RequestOptions::JSON];
                return $body['callbackList'][0]['handleCode'] === 200;
            }))
            ->once()
            ->andReturn(new Response(200, [], '{"code":200}'));

        $apiRequest->callback(1, 20240101000000);
        $this->addToAssertionCount(1);
    }

    public function testMultipleCallbackEmptyData(): void
    {
        $config = new Config();
        $apiRequest = new ApiRequest($config);

        $result = $apiRequest->multipleCallback([]);
        $this->assertNull($result);
    }

    public function testMultipleCallbackBuildsCorrectPayload(): void
    {
        $config = new Config();
        $config->setBaseUri('http://admin.test:8080');
        $config->setServerUrlPath('/xxl-job-admin');

        $apiRequest = m::mock(ApiRequest::class, [$config])->makePartial();
        $apiRequest->shouldReceive('request')
            ->with('POST', '/api/callback', m::on(function ($options) {
                $body = $options[RequestOptions::JSON];
                return count($body['callbackList']) === 2
                    && $body['callbackList'][0]['logId'] === 1
                    && $body['callbackList'][0]['logDateTime'] === 100
                    && $body['callbackList'][1]['logId'] === 2
                    && $body['callbackList'][1]['logDateTime'] === 200;
            }))
            ->once()
            ->andReturn(new Response(200, [], '{"code":200}'));

        $apiRequest->multipleCallback([
            ['logId' => 1, 'logDateTime' => 100],
            ['logId' => 2, 'logDateTime' => 200],
        ], 500, 'killed');
        $this->addToAssertionCount(1);
    }

    public function testRequestInjectsTokenHeader(): void
    {
        $config = new Config();
        $config->setAccessToken('secret');
        $config->setAppName('my-app');
        $config->setBaseUri('http://admin.test:8080');
        $config->setServerUrlPath('');
        $config->setGuzzleConfig(['timeout' => 10]);

        $response = m::mock(ResponseInterface::class);

        $guzzleClient = m::mock(Client::class);
        $guzzleClient->shouldReceive('request')
            ->with('POST', '/api/test', m::on(function ($options) {
                return isset($options[RequestOptions::HEADERS]['XXL-JOB-ACCESS-TOKEN'])
                    && $options[RequestOptions::HEADERS]['XXL-JOB-ACCESS-TOKEN'] === 'secret'
                    && isset($options[RequestOptions::HEADERS]['XXL-JOB-APPNAME'])
                    && $options[RequestOptions::HEADERS]['XXL-JOB-APPNAME'] === 'my-app';
            }))
            ->once()
            ->andReturn($response);

        // Partially mock to replace createClient
        $apiRequest = m::mock(ApiRequest::class, [$config])->makePartial();
        $apiRequest->shouldReceive('createClient')->once()->andReturn($guzzleClient);

        $result = $apiRequest->request('POST', '/api/test');
        $this->assertSame($response, $result);
    }

    public function testRequestSkipsTokenWhenEmpty(): void
    {
        $config = new Config();
        $config->setAccessToken(''); // 空 token
        $config->setBaseUri('http://admin.test:8080');
        $config->setServerUrlPath('');
        $config->setGuzzleConfig(['timeout' => 10]);

        $response = m::mock(ResponseInterface::class);

        $guzzleClient = m::mock(Client::class);
        $guzzleClient->shouldReceive('request')
            ->with('POST', '/api/test', m::on(function ($options) {
                return ! isset($options[RequestOptions::HEADERS]['XXL-JOB-ACCESS-TOKEN'])
                    && ! isset($options[RequestOptions::HEADERS]['XXL-JOB-APPNAME']);
            }))
            ->once()
            ->andReturn($response);

        $apiRequest = m::mock(ApiRequest::class, [$config])->makePartial();
        $apiRequest->shouldReceive('createClient')->once()->andReturn($guzzleClient);

        $result = $apiRequest->request('POST', '/api/test');
        $this->assertSame($response, $result);
    }

    public function testCallbackRejectsBusinessErrorCode(): void
    {
        $config = new Config();
        $apiRequest = m::mock(ApiRequest::class, [$config])->makePartial();
        $apiRequest->shouldReceive('request')
            ->once()
            ->andReturn(new Response(200, [], '{"code":502,"msg":"rate limit"}'));

        $this->expectException(XxlJobException::class);
        $this->expectExceptionMessage('code 502');
        $apiRequest->callback(1, 20240101000000, 200);
    }

    public function testCallbackRejectsEmptyResponse(): void
    {
        $config = new Config();
        $apiRequest = m::mock(ApiRequest::class, [$config])->makePartial();
        $apiRequest->shouldReceive('request')
            ->once()
            ->andReturn(new Response(200, [], ''));

        $this->expectException(XxlJobException::class);
        $this->expectExceptionMessage('empty response');
        $apiRequest->callback(1, 20240101000000, 200);
    }

    public function testCallReturnsDecodedResponse(): void
    {
        $config = new Config();
        $apiRequest = m::mock(ApiRequest::class, [$config])->makePartial();
        $apiRequest->shouldReceive('request')
            ->once()
            ->with('POST', '/api/addJob', [RequestOptions::JSON => ['name' => 'demo']])
            ->andReturn(new Response(200, [], '{"code":200,"data":42}'));

        $result = $apiRequest->call('/api/addJob', ['name' => 'demo']);

        $this->assertSame(200, $result['code']);
        $this->assertSame(42, $result['data']);
    }

    public function testCallWrapsGuzzleException(): void
    {
        $config = new Config();
        $apiRequest = m::mock(ApiRequest::class, [$config])->makePartial();
        $apiRequest->shouldReceive('request')
            ->once()
            ->andThrow(new ConnectException('connection refused', new Request('POST', '/api/stopJob')));

        try {
            $apiRequest->call('/api/stopJob', ['id' => 1]);
            $this->fail('expected XxlJobException');
        } catch (XxlJobException $exception) {
            $this->assertStringContainsString('/api/stopJob', $exception->getMessage());
            $this->assertStringContainsString('connection refused', $exception->getMessage());
            $this->assertInstanceOf(ConnectException::class, $exception->getPrevious());
        }
    }

    public function testRegistryRejectsBusinessError(): void
    {
        $config = new Config();
        $apiRequest = m::mock(ApiRequest::class, [$config])->makePartial();
        $apiRequest->shouldReceive('request')
            ->once()
            ->andReturn(new Response(200, [], '{"code":500,"msg":"token invalid"}'));

        $this->expectException(XxlJobException::class);
        $this->expectExceptionMessage('code 500');
        $apiRequest->registry('my-app', 'http://localhost:9501/');
    }

    public function testRegistryRemoveRejectsHttpError(): void
    {
        $config = new Config();
        $apiRequest = m::mock(ApiRequest::class, [$config])->makePartial();
        $apiRequest->shouldReceive('request')
            ->once()
            ->andReturn(new Response(500, [], 'server error'));

        $this->expectException(XxlJobException::class);
        $this->expectExceptionMessage('HTTP status 500');
        $apiRequest->registryRemove('my-app', 'http://localhost:9501/');
    }
}
