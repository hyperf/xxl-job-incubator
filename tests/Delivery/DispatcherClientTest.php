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

namespace HyperfTest\XxlJob\Delivery;

use Hyperf\Process\ProcessCollector;
use Hyperf\XxlJob\Api\CallbackReporter;
use Hyperf\XxlJob\Config;
use Hyperf\XxlJob\Delivery\DispatcherClient;
use Hyperf\XxlJob\Delivery\JobPipeFileStore;
use Hyperf\XxlJob\Delivery\JobPipeMessage;
use Hyperf\XxlJob\Exception\GlueHandlerExecutionException;
use Hyperf\XxlJob\Process\JobDispatcherProcess;
use Hyperf\XxlJob\Requests\RunRequest;
use Hyperf\XxlJob\Runtime\RuntimePaths;
use Mockery as m;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use Swoole\Coroutine\Socket;
use Swoole\Process;

/**
 * @internal
 * @covers \Hyperf\XxlJob\Delivery\DispatcherClient
 */
class DispatcherClientTest extends TestCase
{
    protected function tearDown(): void
    {
        m::close();
        $ref = new ReflectionClass(ProcessCollector::class);
        $property = $ref->getProperty('processes');
        $property->setAccessible(true);
        $property->setValue(null, []);
    }

    public function testMissingDispatcherProcessFailsAndCallbacks(): void
    {
        $reporter = m::mock(CallbackReporter::class);
        $reporter->shouldReceive('failSafely')
            ->once()
            ->with(m::type(RunRequest::class), m::pattern('/dispatcher process is unavailable/'));
        $client = $this->createClient($reporter);

        $this->expectException(GlueHandlerExecutionException::class);
        $client->send(new JobPipeMessage($this->createRunRequest()));
    }

    public function testFailedSocketSendIsNotSilent(): void
    {
        $reporter = m::mock(CallbackReporter::class);
        $reporter->shouldReceive('failSafely')
            ->once()
            ->with(m::type(RunRequest::class), m::pattern('/pipe send failed/'));
        $client = $this->createClient($reporter);
        $socket = $this->registerDispatcherSocket();
        $socket->shouldReceive('send')->once()->andReturnFalse();

        $this->expectException(GlueHandlerExecutionException::class);
        $client->send(new JobPipeMessage($this->createRunRequest()));
    }

    public function testLargeMessageUsesTemporaryPayloadFile(): void
    {
        $reporter = m::mock(CallbackReporter::class);
        $reporter->shouldNotReceive('failSafely');
        $client = $this->createClient($reporter);
        $socket = $this->registerDispatcherSocket();
        $envelope = null;
        $socket->shouldReceive('send')
            ->once()
            ->with(m::on(static function (string $payload) use (&$envelope): bool {
                $envelope = unserialize($payload);
                return strlen($payload) <= JobDispatcherProcess::RECV_LENGTH;
            }), 10)
            ->andReturnUsing(static fn (string $payload): int => strlen($payload));
        $request = RunRequest::create(array_merge($this->createRunRequest()->jsonSerialize(), [
            'glueType' => 'GLUE_PHP',
            'glueSource' => str_repeat('x', JobDispatcherProcess::RECV_LENGTH),
        ]));

        $client->send(new JobPipeMessage($request));

        self::assertInstanceOf(JobPipeMessage::class, $envelope);
        self::assertNotNull($envelope->payloadFile);
        self::assertSame(100, $envelope->logId);
        self::assertSame(123456, $envelope->logDateTime);
        self::assertFileExists($envelope->payloadFile);
        $payloadFile = $envelope->payloadFile;
        $envelope->resolve();
        self::assertSame($request->getGlueSource(), $envelope->runRequest?->getGlueSource());
        self::assertSame(100, $envelope->runRequest?->getLogId());
        self::assertFileDoesNotExist($payloadFile);
    }

    public function testLargeMessageFileIsRemovedWhenSendFails(): void
    {
        $reporter = m::mock(CallbackReporter::class);
        $reporter->shouldReceive('failSafely')->once();
        $client = $this->createClient($reporter);
        $socket = $this->registerDispatcherSocket();
        $envelope = null;
        $socket->shouldReceive('send')
            ->once()
            ->with(m::on(static function (string $payload) use (&$envelope): bool {
                $envelope = unserialize($payload);
                return true;
            }), 10)
            ->andReturnFalse();
        $request = RunRequest::create(array_merge($this->createRunRequest()->jsonSerialize(), [
            'glueSource' => str_repeat('x', JobDispatcherProcess::RECV_LENGTH),
        ]));

        try {
            $client->send(new JobPipeMessage($request));
            self::fail('Expected delivery failure.');
        } catch (GlueHandlerExecutionException) {
            self::assertInstanceOf(JobPipeMessage::class, $envelope);
            self::assertNotNull($envelope->payloadFile);
            self::assertFileDoesNotExist($envelope->payloadFile);
        }
    }

    public function testKillFailureReplyIsReturnedToCaller(): void
    {
        $store = $this->createStore();
        $replyId = str_repeat('a', 32);
        try {
            $client = new DispatcherClient($store, m::mock(CallbackReporter::class));
            $socket = $this->registerDispatcherSocket();
            $socket->shouldReceive('send')->once()->andReturnUsing(static function (string $payload) use ($store, $replyId): int {
                $store->publishReply($replyId, 500, 'kill failed');
                return strlen($payload);
            });

            $this->expectException(GlueHandlerExecutionException::class);
            $this->expectExceptionMessage('kill failed');
            $client->send(new JobPipeMessage(killJobId: 1, replyId: $replyId));
        } finally {
            $this->cleanupStore($store);
        }
    }

    public function testKillSuccessReplyReturnsNormally(): void
    {
        $store = $this->createStore();
        $replyId = str_repeat('b', 32);
        try {
            $client = new DispatcherClient($store, m::mock(CallbackReporter::class));
            $socket = $this->registerDispatcherSocket();
            $socket->shouldReceive('send')->once()->andReturnUsing(static function (string $payload) use ($store, $replyId): int {
                $store->publishReply($replyId, 200);
                return strlen($payload);
            });

            $client->send(new JobPipeMessage(killJobId: 1, replyId: $replyId));
            self::assertNull($store->consumeReply($replyId));
        } finally {
            $this->cleanupStore($store);
        }
    }

    private function createClient(CallbackReporter $reporter): DispatcherClient
    {
        return new DispatcherClient($this->createStore(), $reporter);
    }

    private function createStore(): JobPipeFileStore
    {
        $config = new Config();
        $config->setAppName('ack-test');
        $config->setLogFileDir('/tmp/ack-test-' . uniqid('', true));
        return new JobPipeFileStore(new RuntimePaths($config));
    }

    private function cleanupStore(JobPipeFileStore $store): void
    {
        $store->cleanup(-1);
        if (is_dir($store->getDirectory())) {
            rmdir($store->getDirectory());
        }
    }

    private function createRunRequest(): RunRequest
    {
        return RunRequest::create([
            'jobId' => 1,
            'logId' => 100,
            'logDateTime' => 123456,
            'glueType' => 'BEAN',
            'executorHandler' => 'demo',
        ]);
    }

    private function registerDispatcherSocket(): m\MockInterface&Socket
    {
        $socket = m::mock(Socket::class);
        $process = m::mock(Process::class);
        $process->shouldReceive('exportSocket')->once()->andReturn($socket);
        ProcessCollector::add(JobDispatcherProcess::JOB_DISPATCHER_NAME, $process);
        return $socket;
    }
}
