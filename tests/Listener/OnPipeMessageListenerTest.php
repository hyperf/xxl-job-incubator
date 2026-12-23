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

use Hyperf\Contract\StdoutLoggerInterface;
use Hyperf\Process\Event\PipeMessage;
use Hyperf\XxlJob\Api\CallbackReporter;
use Hyperf\XxlJob\Config;
use Hyperf\XxlJob\Delivery\JobPipeFileStore;
use Hyperf\XxlJob\Delivery\JobPipeMessage;
use Hyperf\XxlJob\Exception\XxlJobException;
use Hyperf\XxlJob\Listener\OnPipeMessageListener;
use Hyperf\XxlJob\Runtime\RuntimePaths;
use Hyperf\XxlJob\Service\JobSerialExecutionService;
use Mockery as m;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Swoole\Coroutine;

/**
 * @internal
 * @covers \Hyperf\XxlJob\Listener\OnPipeMessageListener
 */
class OnPipeMessageListenerTest extends TestCase
{
    protected function tearDown(): void
    {
        m::close();
    }

    public function testKillFailurePublishesFailureReply(): void
    {
        $store = $this->createStore('ack-listener-test');
        $replyId = str_repeat('c', 32);
        try {
            $serialService = m::mock(JobSerialExecutionService::class);
            $serialService->shouldReceive('handle')->once()->with(null, 1)->andThrow(new XxlJobException('kill failed'));
            $container = m::mock(ContainerInterface::class);
            $container->shouldReceive('get')->once()->with(JobSerialExecutionService::class)->andReturn($serialService);
            $logger = m::mock(StdoutLoggerInterface::class);
            $logger->shouldReceive('error')->once()->with('kill failed');
            $listener = new OnPipeMessageListener($container, $logger, $store, m::mock(CallbackReporter::class));

            $listener->process(new PipeMessage(new JobPipeMessage(killJobId: 1, replyId: $replyId)));
            Coroutine::sleep(0.05);

            $reply = $store->consumeReply($replyId);
            self::assertSame(500, $reply['code']);
            self::assertSame('kill failed', $reply['msg']);
        } finally {
            $this->cleanupStore($store);
        }
    }

    public function testInvalidPayloadFileCallbacksEnvelopedLogId(): void
    {
        $store = $this->createStore('invalid-payload-test');
        try {
            $payloadFile = $store->putPayload('not a serialized message');
            $container = m::mock(ContainerInterface::class);
            $container->shouldNotReceive('get');
            $logger = m::mock(StdoutLoggerInterface::class);
            $logger->shouldReceive('error')->once();
            $reporter = m::mock(CallbackReporter::class);
            $reporter->shouldReceive('failByLogIdSafely')
                ->once()
                ->with(100, 123456, m::type('string'));
            $listener = new OnPipeMessageListener($container, $logger, $store, $reporter);

            $listener->process(new PipeMessage(new JobPipeMessage(
                payloadFile: $payloadFile,
                logId: 100,
                logDateTime: 123456,
            )));
            Coroutine::sleep(0.05);

            self::assertFileDoesNotExist($payloadFile);
        } finally {
            $this->cleanupStore($store);
        }
    }

    public function testUnexpectedErrorWithoutReplyOrLogIdDoesNotEscapeCoroutine(): void
    {
        $store = $this->createStore('safe-error-test');
        $serialService = m::mock(JobSerialExecutionService::class);
        $serialService->shouldReceive('handle')->once()->with(null, 0)->andThrow(new XxlJobException('RunRequest or valid killJobId is required.'));
        $container = m::mock(ContainerInterface::class);
        $container->shouldReceive('get')->once()->with(JobSerialExecutionService::class)->andReturn($serialService);
        $logger = m::mock(StdoutLoggerInterface::class);
        $logger->shouldReceive('error')->once()->with('RunRequest or valid killJobId is required.');
        $reporter = m::mock(CallbackReporter::class);
        $reporter->shouldNotReceive('failByLogIdSafely');
        $listener = new OnPipeMessageListener($container, $logger, $store, $reporter);

        $listener->process(new PipeMessage(new JobPipeMessage(runRequest: null, killJobId: 0)));
        Coroutine::sleep(0.05);

        $this->addToAssertionCount(1);
    }

    public function testNonJobPipeMessageDoesNotResolveExecutionService(): void
    {
        $store = $this->createStore('ignore-non-job-message');
        try {
            $container = m::mock(ContainerInterface::class);
            $container->shouldNotReceive('get');
            $logger = m::mock(StdoutLoggerInterface::class);
            $reporter = m::mock(CallbackReporter::class);
            $listener = new OnPipeMessageListener($container, $logger, $store, $reporter);

            $listener->process(new PipeMessage('other-message'));
            $this->addToAssertionCount(1);
        } finally {
            $this->cleanupStore($store);
        }
    }

    private function createStore(string $appName): JobPipeFileStore
    {
        $config = new Config();
        $config->setAppName($appName);
        $config->setLogFileDir('/tmp/' . $appName . '-' . uniqid('', true));
        return new JobPipeFileStore(new RuntimePaths($config));
    }

    private function cleanupStore(JobPipeFileStore $store): void
    {
        $store->cleanup(-1);
        if (is_dir($store->getDirectory())) {
            rmdir($store->getDirectory());
        }
    }
}
