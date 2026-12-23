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

namespace HyperfTest\XxlJob\Service;

use Hyperf\Contract\StdoutLoggerInterface;
use Hyperf\Engine\Channel;
use Hyperf\XxlJob\Api\CallbackMessage;
use Hyperf\XxlJob\Api\CallbackReporter;
use Hyperf\XxlJob\Config;
use Hyperf\XxlJob\Enum\ExecutorBlockStrategyEnum;
use Hyperf\XxlJob\Exception\XxlJobException;
use Hyperf\XxlJob\Glue\GlueHandlerManager;
use Hyperf\XxlJob\Infrastructure\Os\ProcessInspector;
use Hyperf\XxlJob\Requests\RunRequest;
use Hyperf\XxlJob\Runtime\DispatcherState;
use Hyperf\XxlJob\Runtime\JobRunInfoStore;
use Hyperf\XxlJob\Runtime\RunningJobRegistry;
use Hyperf\XxlJob\Runtime\RuntimePaths;
use Hyperf\XxlJob\Service\CoverEarlyQueue;
use Hyperf\XxlJob\Service\JobKiller;
use Hyperf\XxlJob\Service\JobSerialExecutionService;
use Hyperf\XxlJob\Service\SerialQueue;
use Mockery as m;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use RuntimeException;
use Swoole\Coroutine;

/**
 * @internal
 * @covers \Hyperf\XxlJob\Service\CoverEarlyQueue
 * @covers \Hyperf\XxlJob\Service\JobSerialExecutionService
 * @covers \Hyperf\XxlJob\Service\SerialQueue
 */
class JobSerialExecutionServiceTest extends TestCase
{
    private GlueHandlerManager&m\MockInterface $glueHandlerManager;

    private CallbackReporter&m\MockInterface $callbackReporter;

    private JobKiller&m\MockInterface $jobKiller;

    private RunningJobRegistry $runningJobRegistry;

    private JobRunInfoStore $runInfoStore;

    private DispatcherState $dispatcherState;

    private m\MockInterface&StdoutLoggerInterface $stdoutLogger;

    protected function setUp(): void
    {
        $config = new Config();
        $this->glueHandlerManager = m::mock(GlueHandlerManager::class);
        $this->callbackReporter = m::mock(CallbackReporter::class);
        $this->jobKiller = m::mock(JobKiller::class);
        $this->runningJobRegistry = new RunningJobRegistry();
        $this->runInfoStore = new JobRunInfoStore(new RuntimePaths($config), new ProcessInspector());
        $this->dispatcherState = new DispatcherState();
        $this->stdoutLogger = m::mock(StdoutLoggerInterface::class);
        $this->callbackReporter->shouldReceive('failManySafely')
            ->with([], CallbackMessage::KILLED_IN_QUEUE)
            ->byDefault();
    }

    protected function tearDown(): void
    {
        m::close();
    }

    public function testKillJobWithRunningTask(): void
    {
        $runRequest = $this->createRunRequest(99);
        $this->runningJobRegistry->put($runRequest);

        $service = $this->createRealService();
        $this->jobKiller->shouldReceive('kill')
            ->with(99, 100, CallbackMessage::STOP_BY_ADMIN)
            ->once()
            ->andReturnTrue();
        $this->callbackReporter->shouldReceive('failManySafely')
            ->once()
            ->with([], CallbackMessage::KILLED_IN_QUEUE);
        $this->callbackReporter->shouldNotReceive('fail');

        $service->handle(killJobId: 99);
        $this->addToAssertionCount(1);
    }

    public function testKillJobWithoutRunningTask(): void
    {
        $service = $this->createRealService();
        $this->jobKiller->shouldReceive('kill')
            ->with(99, 0, CallbackMessage::STOP_BY_ADMIN)
            ->once()
            ->andReturnTrue();

        $service->handle(killJobId: 99);
        $this->addToAssertionCount(1);
    }

    public function testKillFailureIsReported(): void
    {
        $this->runningJobRegistry->put($this->createRunRequest(99));
        $this->jobKiller->shouldReceive('kill')->once()->andReturnFalse();

        $this->expectException(XxlJobException::class);
        $this->createRealService()->handle(killJobId: 99);
    }

    public function testKillJobIdTakesPriorityOverRunRequest(): void
    {
        $runRequest = $this->createRunRequest(99);
        $this->runningJobRegistry->put($runRequest);
        $this->jobKiller->shouldReceive('kill')->once()->andReturnTrue();

        $this->createRealService()->handle($runRequest, 99);
        $this->addToAssertionCount(1);
    }

    public function testDiscardLaterWhenJobRunning(): void
    {
        $runRequest = $this->createRunRequest(1, ExecutorBlockStrategyEnum::DISCARD_LATER);
        $this->runningJobRegistry->put($this->createRunRequest(1));
        $this->callbackReporter->shouldReceive('fail')
            ->once()
            ->with($runRequest, CallbackMessage::DISCARD_LATER);

        $this->createRealService()->handle($runRequest);
        $this->addToAssertionCount(1);
    }

    public function testDiscardLaterWhenNoRunningJob(): void
    {
        $runRequest = $this->createRunRequest(1, ExecutorBlockStrategyEnum::DISCARD_LATER);
        $service = $this->createPartialService();
        $this->callbackReporter->shouldNotReceive('fail');
        $service->shouldReceive('pushJob')->with(1, $runRequest)->once();

        $service->handle($runRequest);
        $this->addToAssertionCount(1);
    }

    public function testCoverEarlySuccess(): void
    {
        $runRequest = $this->createRunRequest(1, ExecutorBlockStrategyEnum::COVER_EARLY);
        $service = $this->createPartialService();
        $service->shouldReceive('coverEarlyJobLoop')->with(1)->once();
        $service->shouldNotReceive('pushJob');
        $this->callbackReporter->shouldNotReceive('fail');

        $service->handle($runRequest);
        $this->addToAssertionCount(1);
    }

    public function testCoverEarlyChannelFull(): void
    {
        $runRequest = $this->createRunRequest(1, ExecutorBlockStrategyEnum::COVER_EARLY);
        $service = $this->createPartialService();

        $fullChannel = new Channel(500);
        for ($i = 0; $i < 500; ++$i) {
            $fullChannel->push(RunRequest::create(['jobId' => $i]), 0.1);
        }
        $this->getCoverEarlyQueue($service)->setChannel(1, $fullChannel);

        $this->callbackReporter->shouldReceive('fail')
            ->once()
            ->with($runRequest, CallbackMessage::COVER_EARLY_QUEUE_FULL);
        $service->shouldNotReceive('coverEarlyJobLoop');

        $service->handle($runRequest);
        $this->addToAssertionCount(1);
    }

    public function testSerialExecution(): void
    {
        $runRequest = $this->createRunRequest(1, ExecutorBlockStrategyEnum::SERIAL_EXECUTION);
        $service = $this->createPartialService();
        $service->shouldReceive('pushJob')->with(1, $runRequest)->once();

        $service->handle($runRequest);
        $this->addToAssertionCount(1);
    }

    public function testOldLoopDoesNotRemoveNewGenerationAfterKill(): void
    {
        $service = $this->createRealService();
        $serialQueue = $this->getSerialQueue($service);
        $this->jobKiller->shouldReceive('kill')->once()->andReturnTrue();

        $ref = new ReflectionClass(JobSerialExecutionService::class);
        $loop = $ref->getMethod('loop');
        $loop->setAccessible(true);

        $oldChannel = new Channel(10);
        $newChannel = new Channel(10);
        try {
            $serialQueue->setChannel(1, $oldChannel);
            $loop->invoke($service, 1);
            Coroutine::sleep(0.05);

            $service->handle(killJobId: 1);
            $serialQueue->setChannel(1, $newChannel);
            $loop->invoke($service, 1);
            Coroutine::sleep(0.05);

            $oldChannel->push('stop-old-loop');
            Coroutine::sleep(0.05);

            self::assertSame($newChannel, $serialQueue->channel(1));
            self::assertTrue($serialQueue->isStarted(1));
        } finally {
            $oldChannel->close();
            $newChannel->close();
            Coroutine::sleep(0.05);
        }
    }

    public function testKillDrainsCoverEarlyQueue(): void
    {
        $service = $this->createRealService();
        $serialReq = $this->createRunRequest(1, ExecutorBlockStrategyEnum::SERIAL_EXECUTION, 101);
        $cover1 = $this->createRunRequest(1, ExecutorBlockStrategyEnum::COVER_EARLY, 201);
        $cover2 = $this->createRunRequest(1, ExecutorBlockStrategyEnum::COVER_EARLY, 202);
        $this->getSerialQueue($service)->setChannel(1, $this->createChannelWithRequests([$serialReq]));
        $this->getCoverEarlyQueue($service)->setChannel(1, $this->createChannelWithRequests([$cover1, $cover2]));
        $this->callbackReporter->shouldReceive('failManySafely')
            ->once()
            ->with([$serialReq, $cover1, $cover2], CallbackMessage::KILLED_IN_QUEUE);
        $this->jobKiller->shouldReceive('kill')->once()->andReturnTrue();

        $service->handle(killJobId: 1);

        self::assertTrue($this->getSerialQueue($service)->isEmpty());
        self::assertTrue($this->getCoverEarlyQueue($service)->isEmpty());
    }

    public function testKillTerminatesRunningJobBeforeNotifyingQueuedRequests(): void
    {
        $service = $this->createRealService();
        $serialReq = $this->createRunRequest(1, ExecutorBlockStrategyEnum::SERIAL_EXECUTION, 101);
        $this->getSerialQueue($service)->setChannel(1, $this->createChannelWithRequests([$serialReq]));
        $killed = false;
        $this->jobKiller->shouldReceive('kill')
            ->once()
            ->with(1, 0, CallbackMessage::STOP_BY_ADMIN)
            ->andReturnUsing(function () use (&$killed): bool {
                $killed = true;
                return true;
            });
        $this->callbackReporter->shouldReceive('failManySafely')
            ->once()
            ->andReturnUsing(function (array $requests, string $message) use (&$killed, $service, $serialReq): void {
                self::assertTrue($killed);
                self::assertSame([$serialReq], $requests);
                self::assertSame(CallbackMessage::KILLED_IN_QUEUE, $message);
                self::assertTrue($this->getSerialQueue($service)->isEmpty());
                self::assertTrue($this->getCoverEarlyQueue($service)->isEmpty());
            });

        $service->handle(killJobId: 1);
        self::assertTrue($killed);
    }

    public function testKillFailureStillNotifiesQueuedRequests(): void
    {
        $service = $this->createRealService();
        $serialReq = $this->createRunRequest(1, ExecutorBlockStrategyEnum::SERIAL_EXECUTION, 101);
        $this->getSerialQueue($service)->setChannel(1, $this->createChannelWithRequests([$serialReq]));
        $this->callbackReporter->shouldReceive('failManySafely')
            ->once()
            ->with([$serialReq], CallbackMessage::KILLED_IN_QUEUE);
        $this->jobKiller->shouldReceive('kill')->once()->andReturnFalse();

        try {
            $service->handle(killJobId: 1);
            self::fail('Kill failure should be reported.');
        } catch (XxlJobException $exception) {
            self::assertStringContainsString('JobId:1 could not be killed', $exception->getMessage());
        }
    }

    public function testKillToleratesChannelPopRace(): void
    {
        $service = $this->createRealService();
        $channel = m::mock(Channel::class);
        $channel->shouldReceive('isEmpty')->andReturnFalse();
        $channel->shouldReceive('pop')->andReturnFalse();
        $this->getSerialQueue($service)->setChannel(1, $channel);
        $this->callbackReporter->shouldReceive('failManySafely')
            ->once()
            ->with([], CallbackMessage::KILLED_IN_QUEUE);
        $this->jobKiller->shouldReceive('kill')->once()->andReturnTrue();

        $service->handle(killJobId: 1);
        $this->addToAssertionCount(1);
    }

    public function testRunIsRejectedWhenDispatcherIsShuttingDown(): void
    {
        $this->dispatcherState->stopAccepting();
        $runRequest = $this->createRunRequest(1);
        $this->callbackReporter->shouldReceive('fail')
            ->once()
            ->with($runRequest, CallbackMessage::SHUTTING_DOWN);

        $this->createRealService()->handle($runRequest);
        $this->addToAssertionCount(1);
    }

    public function testFailPendingJobsIncludesProcessingRunningAndQueuedRequests(): void
    {
        $service = $this->createRealService();
        $ref = new ReflectionClass($service);
        $processing = $ref->getProperty('processing');
        $processing->setAccessible(true);
        $processingRequest = $this->createRunRequest(1, ExecutorBlockStrategyEnum::SERIAL_EXECUTION, 301);
        $processing->setValue($service, [301 => $processingRequest]);
        $runningReq = $this->createRunRequest(1, ExecutorBlockStrategyEnum::SERIAL_EXECUTION, 100);
        $this->runningJobRegistry->put($runningReq);
        $serialReq = $this->createRunRequest(1, ExecutorBlockStrategyEnum::SERIAL_EXECUTION, 101);
        $coverReq = $this->createRunRequest(1, ExecutorBlockStrategyEnum::COVER_EARLY, 201);
        $this->getSerialQueue($service)->setChannel(1, $this->createChannelWithRequests([$serialReq]));
        $this->getCoverEarlyQueue($service)->setChannel(1, $this->createChannelWithRequests([$coverReq]));
        $this->callbackReporter->shouldReceive('failMany')
            ->once()
            ->with([$processingRequest, $runningReq, $serialReq, $coverReq], 'dispatcher shutdown');
        self::assertTrue($service->hasPendingJobs());

        $service->failPendingJobs('dispatcher shutdown');

        self::assertTrue($this->getSerialQueue($service)->isEmpty());
        self::assertTrue($this->getCoverEarlyQueue($service)->isEmpty());
        self::assertSame([], $processing->getValue($service));
    }

    public function testHandleThrowsWhenRunRequestAndKillJobIdBothMissing(): void
    {
        $this->expectException(XxlJobException::class);
        $this->expectExceptionMessage('RunRequest or valid killJobId is required.');
        $this->createRealService()->handle(null, 0);
    }

    public function testCoverEarlyDrainsExistingSerialQueue(): void
    {
        $service = $this->createRealService();
        $r1 = $this->createRunRequest(1, ExecutorBlockStrategyEnum::SERIAL_EXECUTION, 101);
        $r2 = $this->createRunRequest(1, ExecutorBlockStrategyEnum::SERIAL_EXECUTION, 102);
        $this->getSerialQueue($service)->setChannel(1, $this->createChannelWithRequests([$r1, $r2]));
        $this->callbackReporter->shouldReceive('failMany')
            ->once()
            ->with([$r1, $r2], CallbackMessage::COVER_EARLY);

        $method = (new ReflectionClass($service))->getMethod('drainSerialQueue');
        $method->setAccessible(true);
        $method->invoke($service, 1, CallbackMessage::COVER_EARLY);

        self::assertTrue($this->getSerialQueue($service)->channel(1)->isEmpty());
    }

    public function testDrainSerialQueueToleratesCallbackFailure(): void
    {
        $this->stdoutLogger->shouldReceive('error')->once()->with(m::pattern('/failed to callback drained serial queue/'));
        $service = $this->createRealService();
        $r1 = $this->createRunRequest(1, ExecutorBlockStrategyEnum::SERIAL_EXECUTION, 101);
        $this->getSerialQueue($service)->setChannel(1, $this->createChannelWithRequests([$r1]));
        $this->callbackReporter->shouldReceive('failMany')
            ->once()
            ->andThrow(new RuntimeException('admin timeout'));

        $method = (new ReflectionClass($service))->getMethod('drainSerialQueue');
        $method->setAccessible(true);
        $method->invoke($service, 1, CallbackMessage::COVER_EARLY);

        self::assertTrue($this->getSerialQueue($service)->channel(1)->isEmpty());
    }

    public function testCoverEarlyLoopCallbacksFailureOnUnexpectedException(): void
    {
        $this->stdoutLogger->shouldReceive('error')->once()->with(m::pattern('/cover early failed: kill exploded/'));
        $this->runningJobRegistry->put($this->createRunRequest(1, ExecutorBlockStrategyEnum::SERIAL_EXECUTION, 100));
        $newRequest = $this->createRunRequest(1, ExecutorBlockStrategyEnum::COVER_EARLY, 201);
        $this->jobKiller->shouldReceive('kill')->once()->andThrow(new RuntimeException('kill exploded'));
        $this->callbackReporter->shouldReceive('failSafely')
            ->once()
            ->with($newRequest, m::pattern('/cover early failed: kill exploded/'));

        $service = $this->createPartialService();
        $service->shouldNotReceive('pushJob');

        $channel = new Channel(10);
        $coverQueue = $this->getCoverEarlyQueue($service);
        $coverQueue->setChannel(1, $channel);
        $channel->push($newRequest);

        $loop = (new ReflectionClass(JobSerialExecutionService::class))->getMethod('coverEarlyJobLoop');
        $loop->setAccessible(true);
        try {
            $loop->invoke($service, 1);
            Coroutine::sleep(0.05);
            $this->addToAssertionCount(1);
        } finally {
            $channel->close();
            $coverQueue->remove(1, $channel);
            Coroutine::sleep(0.05);
        }
    }

    public function testFailPendingJobsKillsRunningTask(): void
    {
        $running = $this->createRunRequest(1, ExecutorBlockStrategyEnum::SERIAL_EXECUTION, 100);
        $jobRun = $this->runningJobRegistry->put($running);
        $jobRun->coroutineId = 999;

        $this->jobKiller->shouldReceive('kill')->once()->with(1, 100, 'shutdown')->andReturnTrue();
        $this->callbackReporter->shouldReceive('failMany')
            ->once()
            ->with([$running], 'shutdown');

        $this->createRealService()->failPendingJobs('shutdown');
        $this->addToAssertionCount(1);
    }

    public function testKillDoesNotBlockOnSlowQueuedCallbacksAndTracksProcessing(): void
    {
        $service = $this->createRealService();
        $serialReq = $this->createRunRequest(1, ExecutorBlockStrategyEnum::SERIAL_EXECUTION, 101);
        $this->getSerialQueue($service)->setChannel(1, $this->createChannelWithRequests([$serialReq]));
        $callbackFinished = false;
        $this->jobKiller->shouldReceive('kill')
            ->once()
            ->with(1, 0, CallbackMessage::STOP_BY_ADMIN)
            ->andReturnTrue();
        $this->callbackReporter->shouldReceive('failManySafely')
            ->once()
            ->with([$serialReq], CallbackMessage::KILLED_IN_QUEUE)
            ->andReturnUsing(function () use (&$callbackFinished): void {
                Coroutine::sleep(0.2);
                $callbackFinished = true;
            });

        $startedAt = microtime(true);
        $service->handle(killJobId: 1);
        $elapsed = microtime(true) - $startedAt;

        self::assertLessThan(0.15, $elapsed);
        self::assertFalse($callbackFinished);
        self::assertTrue($service->hasPendingJobs());

        $deadline = microtime(true) + 2;
        while (! $callbackFinished && microtime(true) < $deadline) {
            Coroutine::sleep(0.01);
        }
        self::assertTrue($callbackFinished);
        self::assertFalse($service->hasPendingJobs());
    }

    private function createRunRequest(
        int $jobId = 1,
        string $strategy = ExecutorBlockStrategyEnum::SERIAL_EXECUTION,
        int $logId = 100,
        int $logDateTime = 20240101120000
    ): RunRequest {
        return RunRequest::create([
            'jobId' => $jobId,
            'logId' => $logId,
            'logDateTime' => $logDateTime,
            'executorBlockStrategy' => $strategy,
            'glueType' => 'BEAN',
            'executorHandler' => 'testHandler',
        ]);
    }

    /**
     * @return JobSerialExecutionService&m\MockInterface
     */
    private function createPartialService(): JobSerialExecutionService
    {
        $service = m::mock(JobSerialExecutionService::class, [
            $this->glueHandlerManager,
            $this->callbackReporter,
            $this->jobKiller,
            $this->runningJobRegistry,
            $this->runInfoStore,
            $this->dispatcherState,
            $this->stdoutLogger,
        ])->makePartial();
        $service->shouldAllowMockingProtectedMethods();
        $service->shouldReceive('coverEarlyJobLoop')->byDefault();
        $service->shouldReceive('pushJob')->byDefault();
        $service->shouldReceive('loop')->byDefault();
        return $service;
    }

    private function createRealService(): JobSerialExecutionService
    {
        return new JobSerialExecutionService(
            $this->glueHandlerManager,
            $this->callbackReporter,
            $this->jobKiller,
            $this->runningJobRegistry,
            $this->runInfoStore,
            $this->dispatcherState,
            $this->stdoutLogger,
        );
    }

    private function createChannelWithRequests(array $requests): Channel
    {
        $channel = new Channel(10);
        foreach ($requests as $request) {
            $channel->push($request);
        }
        return $channel;
    }

    private function getSerialQueue(JobSerialExecutionService $service): SerialQueue
    {
        $prop = (new ReflectionClass(JobSerialExecutionService::class))->getProperty('serialQueue');
        $prop->setAccessible(true);
        return $prop->getValue($service);
    }

    private function getCoverEarlyQueue(JobSerialExecutionService $service): CoverEarlyQueue
    {
        $prop = (new ReflectionClass(JobSerialExecutionService::class))->getProperty('coverEarlyQueue');
        $prop->setAccessible(true);
        return $prop->getValue($service);
    }
}
