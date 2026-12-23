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

use Hyperf\XxlJob\Config;
use Hyperf\XxlJob\Delivery\DispatcherClient;
use Hyperf\XxlJob\Delivery\JobPipeMessage;
use Hyperf\XxlJob\Exception\GlueHandlerExecutionException;
use Hyperf\XxlJob\Glue\GlueHandlerManager;
use Hyperf\XxlJob\Handler\JobHandlerDefinition;
use Hyperf\XxlJob\Handler\JobHandlerManager;
use Hyperf\XxlJob\Infrastructure\Engine\RuntimeEnvironment;
use Hyperf\XxlJob\Requests\RunRequest;
use Hyperf\XxlJob\Service\JobKiller;
use Hyperf\XxlJob\Service\JobSerialExecutionService;
use Hyperf\XxlJob\Service\JobService;
use HyperfTest\XxlJob\BarJobClass;
use Mockery as m;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 * @covers \Hyperf\XxlJob\Service\JobService
 */
class JobServiceTest extends TestCase
{
    protected function tearDown(): void
    {
        m::close();
    }

    public function testRejectsUnsupportedGlueTypeBeforeSend(): void
    {
        $glueHandlerManager = m::mock(GlueHandlerManager::class);
        $glueHandlerManager->shouldReceive('supports')->with('GLUE_GROOVY')->andReturnFalse();
        $serialService = m::mock(JobSerialExecutionService::class);
        $serialService->shouldNotReceive('handle');

        $service = $this->createService($glueHandlerManager, serialService: $serialService);

        try {
            $service->executorBlockStrategy(RunRequest::create([
                'jobId' => 1,
                'logId' => 100,
                'logDateTime' => 20240101120000,
                'executorBlockStrategy' => 'SERIAL_EXECUTION',
                'glueType' => 'GLUE_GROOVY',
                'executorHandler' => 'testHandler',
            ]));
            $this->fail('expected GlueHandlerExecutionException');
        } catch (GlueHandlerExecutionException $exception) {
            $this->assertStringContainsString('GLUE_GROOVY', $exception->getMessage());
        }
    }

    public function testScriptJobWithoutExecutorHandlerIsSent(): void
    {
        $glueHandlerManager = m::mock(GlueHandlerManager::class);
        $glueHandlerManager->shouldReceive('supports')->with('GLUE_SHELL')->andReturnTrue();
        $runRequest = RunRequest::create([
            'jobId' => 2,
            'logId' => 101,
            'logDateTime' => 20240101120000,
            'executorBlockStrategy' => 'SERIAL_EXECUTION',
            'glueType' => 'GLUE_SHELL',
        ]);
        $serialService = m::mock(JobSerialExecutionService::class);
        $serialService->shouldReceive('handle')->once()->with($runRequest, 0);

        $service = $this->createService($glueHandlerManager, serialService: $serialService);
        $service->executorBlockStrategy($runRequest);
        $this->addToAssertionCount(1);
    }

    public function testRejectsScriptGlueWhenGlueDisabled(): void
    {
        $glueHandlerManager = m::mock(GlueHandlerManager::class);
        $glueHandlerManager->shouldReceive('supports')->with('GLUE_SHELL')->andReturnTrue();
        $serialService = m::mock(JobSerialExecutionService::class);
        $serialService->shouldNotReceive('handle');

        $config = new Config();
        $config->setGlueEnabled(false);
        $service = $this->createService($glueHandlerManager, $config, serialService: $serialService);

        try {
            $service->executorBlockStrategy(RunRequest::create([
                'jobId' => 3,
                'logId' => 102,
                'logDateTime' => 20240101120000,
                'executorBlockStrategy' => 'SERIAL_EXECUTION',
                'glueType' => 'GLUE_SHELL',
            ]));
            $this->fail('expected GlueHandlerExecutionException');
        } catch (GlueHandlerExecutionException $exception) {
            $this->assertStringContainsString('glue_enabled', $exception->getMessage());
        }
    }

    public function testBeanJobIsAllowedWhenGlueDisabled(): void
    {
        $glueHandlerManager = m::mock(GlueHandlerManager::class);
        $glueHandlerManager->shouldReceive('supports')->with('BEAN')->andReturnTrue();

        $jobHandlerManager = new JobHandlerManager();
        $jobHandlerManager->registerJobHandler('testHandler', new JobHandlerDefinition(
            BarJobClass::class,
            'execute',
            '',
            '',
            'process'
        ));

        $runRequest = RunRequest::create([
            'jobId' => 4,
            'logId' => 103,
            'logDateTime' => 20240101120000,
            'executorBlockStrategy' => 'SERIAL_EXECUTION',
            'glueType' => 'BEAN',
            'executorHandler' => 'testHandler',
        ]);
        $serialService = m::mock(JobSerialExecutionService::class);
        $serialService->shouldReceive('handle')->once()->with($runRequest, 0);

        $config = new Config();
        $config->setGlueEnabled(false);
        $service = $this->createService($glueHandlerManager, $config, $jobHandlerManager, serialService: $serialService);
        $service->executorBlockStrategy($runRequest);
        $this->addToAssertionCount(1);
    }

    public function testSendRoutesToDispatcherClientWhenProcessExists(): void
    {
        $runRequest = RunRequest::create(['jobId' => 1, 'logId' => 100]);
        $runtime = m::mock(RuntimeEnvironment::class);
        $runtime->shouldReceive('hasDispatcherProcess')->once()->andReturnTrue();
        $runtime->shouldReceive('currentWorkerId')->once()->andReturn(2);
        $client = m::mock(DispatcherClient::class);
        $client->shouldReceive('send')
            ->once()
            ->with(m::on(static fn (JobPipeMessage $msg): bool => $msg->runRequest === $runRequest && $msg->fromWorkerId === 2 && $msg->replyId === null));
        $serialService = m::mock(JobSerialExecutionService::class);
        $serialService->shouldNotReceive('handle');

        $service = $this->createService(m::mock(GlueHandlerManager::class), runtime: $runtime, client: $client, serialService: $serialService);
        $service->send($runRequest);
        $this->addToAssertionCount(1);
    }

    public function testSendKillAttachesReplyIdForDispatcher(): void
    {
        $runtime = m::mock(RuntimeEnvironment::class);
        $runtime->shouldReceive('hasDispatcherProcess')->once()->andReturnTrue();
        $runtime->shouldReceive('currentWorkerId')->once()->andReturn(1);
        $client = m::mock(DispatcherClient::class);
        $client->shouldReceive('send')
            ->once()
            ->with(m::on(static fn (JobPipeMessage $msg): bool => $msg->killJobId === 9 && is_string($msg->replyId) && strlen($msg->replyId) === 32));

        $service = $this->createService(m::mock(GlueHandlerManager::class), runtime: $runtime, client: $client);
        $service->send(killJobId: 9);
        $this->addToAssertionCount(1);
    }

    public function testCoroutineServerRunsJobInlineWithoutDispatcherPipe(): void
    {
        $runRequest = RunRequest::create(['jobId' => 1, 'logId' => 100]);
        $runtime = m::mock(RuntimeEnvironment::class);
        $runtime->shouldReceive('hasDispatcherProcess')->once()->andReturnFalse();
        $client = m::mock(DispatcherClient::class);
        $client->shouldNotReceive('send');
        $serialService = m::mock(JobSerialExecutionService::class);
        $serialService->shouldReceive('handle')->once()->with($runRequest, 0);

        $service = $this->createService(m::mock(GlueHandlerManager::class), runtime: $runtime, client: $client, serialService: $serialService);
        $service->send($runRequest);
        $this->addToAssertionCount(1);
    }

    private function createService(
        m\MockInterface $glueHandlerManager,
        ?Config $config = null,
        ?JobHandlerManager $jobHandlerManager = null,
        ?RuntimeEnvironment $runtime = null,
        ?DispatcherClient $client = null,
        ?JobSerialExecutionService $serialService = null,
    ): JobService {
        if ($runtime === null) {
            $runtime = m::mock(RuntimeEnvironment::class);
            $runtime->shouldReceive('hasDispatcherProcess')->andReturnFalse();
        }
        return new JobService(
            $glueHandlerManager,
            $jobHandlerManager ?? m::mock(JobHandlerManager::class),
            $config ?? new Config(),
            $runtime,
            $client ?? m::mock(DispatcherClient::class),
            $serialService ?? m::mock(JobSerialExecutionService::class),
            m::mock(JobKiller::class),
        );
    }
}
