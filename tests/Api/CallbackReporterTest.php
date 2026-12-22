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

namespace HyperfTest\XxlJob\Api;

use Hyperf\Contract\StdoutLoggerInterface;
use Hyperf\XxlJob\Api\ApiRequest;
use Hyperf\XxlJob\Api\CallbackReporter;
use Hyperf\XxlJob\Requests\RunRequest;
use Mockery as m;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * @internal
 * @covers \Hyperf\XxlJob\Api\CallbackReporter
 */
class CallbackReporterTest extends TestCase
{
    protected function tearDown(): void
    {
        m::close();
    }

    public function testSuccessAndFailDelegateToApiRequest(): void
    {
        $api = m::mock(ApiRequest::class);
        $api->shouldReceive('callback')->once()->with(10, 1000)->ordered();
        $api->shouldReceive('callback')->once()->with(10, 1000, 500, 'boom')->ordered();
        $reporter = new CallbackReporter($api, m::mock(StdoutLoggerInterface::class));
        $req = RunRequest::create(['jobId' => 1, 'logId' => 10, 'logDateTime' => 1000]);

        $reporter->success($req);
        $reporter->fail($req, 'boom');
        $this->addToAssertionCount(1);
    }

    public function testFailSafelyLogsAndSwallowsException(): void
    {
        $api = m::mock(ApiRequest::class);
        $api->shouldReceive('callback')->once()->with(10, 1000, 500, 'boom')->andThrow(new RuntimeException('admin down'));
        $logger = m::mock(StdoutLoggerInterface::class);
        $logger->shouldReceive('error')->once()->with('admin down');
        $reporter = new CallbackReporter($api, $logger);

        $reporter->failSafely(RunRequest::create(['jobId' => 1, 'logId' => 10, 'logDateTime' => 1000]), 'boom');
        $this->addToAssertionCount(1);
    }

    public function testFailManySafelyLogsAndSwallowsException(): void
    {
        $api = m::mock(ApiRequest::class);
        $api->shouldReceive('multipleCallback')->once()->andThrow(new RuntimeException('admin down'));
        $logger = m::mock(StdoutLoggerInterface::class);
        $logger->shouldReceive('error')->once()->with('admin down');
        $reporter = new CallbackReporter($api, $logger);

        $reporter->failManySafely([
            RunRequest::create(['jobId' => 1, 'logId' => 10, 'logDateTime' => 1000]),
        ], 'killed');
        $this->addToAssertionCount(1);
    }

    public function testFailManyConvertsRequestsAndSkipsEmpty(): void
    {
        $api = m::mock(ApiRequest::class);
        $api->shouldReceive('multipleCallback')
            ->once()
            ->with([
                ['logId' => 1, 'logDateTime' => 111],
                ['logId' => 2, 'logDateTime' => 222],
            ], 500, 'killed');
        $reporter = new CallbackReporter($api, m::mock(StdoutLoggerInterface::class));

        $reporter->failMany([], 'ignored');
        $reporter->failMany([
            RunRequest::create(['jobId' => 1, 'logId' => 1, 'logDateTime' => 111]),
            RunRequest::create(['jobId' => 2, 'logId' => 2, 'logDateTime' => 222]),
        ], 'killed');
        $this->addToAssertionCount(1);
    }
}
