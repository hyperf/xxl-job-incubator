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

use Hyperf\Command\Command as HyperfCommand;
use Hyperf\Di\Container;
use Hyperf\XxlJob\Command\JobCommand;
use Hyperf\XxlJob\Exception\XxlJobException;
use Hyperf\XxlJob\Glue\Handlers\BeanCommandHandler;
use Hyperf\XxlJob\Logger\JobExecutorLoggerInterface;
use Hyperf\XxlJob\Logger\JobExecutorStdoutLogger;
use Hyperf\XxlJob\Requests\RunRequest;
use Hyperf\XxlJob\Service\Executor\JobExecutorProcess;
use Mockery as m;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use Symfony\Component\Console\Input\InputInterface;

/**
 * @internal
 * @covers \Hyperf\XxlJob\Command\JobCommand
 */
class JobCommandTest extends TestCase
{
    protected function tearDown(): void
    {
        m::close();
    }

    public function testJobIdRejectsDifferentLogId(): void
    {
        $handler = m::mock(BeanCommandHandler::class);
        $handler->shouldNotReceive('handle');
        $process = m::mock(JobExecutorProcess::class);
        $process->shouldReceive('getJobFileInfo')->once()->with(1)->andReturn([
            'logId' => 200,
            'runRequest' => RunRequest::create(['jobId' => 1, 'logId' => 200]),
        ]);
        $command = $this->createCommand($handler, $process, 100);

        $this->expectException(XxlJobException::class);
        $this->expectExceptionMessage('belongs to another logId');
        $command->handle();
    }

    public function testJobIdExecutesMatchingLogId(): void
    {
        $request = RunRequest::create(['jobId' => 1, 'logId' => 100]);
        $handler = m::mock(BeanCommandHandler::class);
        $handler->shouldReceive('handle')->once()->with($request);
        $process = m::mock(JobExecutorProcess::class);
        $process->shouldReceive('getJobFileInfo')->once()->with(1)->andReturn([
            'logId' => 100,
            'runRequest' => $request,
        ]);
        $command = $this->createCommand($handler, $process, 100);

        $command->handle();
        $this->addToAssertionCount(1);
    }

    public function testJobIdRequiresPositiveLogId(): void
    {
        $handler = m::mock(BeanCommandHandler::class);
        $handler->shouldNotReceive('handle');
        $process = m::mock(JobExecutorProcess::class);
        $process->shouldNotReceive('getJobFileInfo');
        $command = $this->createCommand($handler, $process, 0);

        $this->expectException(XxlJobException::class);
        $this->expectExceptionMessage('logId is required');
        $command->handle();
    }

    public function testDirectHandlerRedefinesLoggerAndResolvesFreshHandler(): void
    {
        $staleHandler = m::mock(BeanCommandHandler::class);
        $staleHandler->shouldNotReceive('handle');
        $freshProcess = m::mock(JobExecutorProcess::class);
        $freshHandler = m::mock(BeanCommandHandler::class);
        $freshHandler->shouldReceive('handle')
            ->once()
            ->with(m::on(static fn (RunRequest $request): bool => $request->getExecutorHandler() === 'demoHandler'
                && $request->getExecutorParams() === 'p=1'
                && $request->getJobId() === 0));

        $container = m::mock(Container::class);
        $container->shouldReceive('define')
            ->once()
            ->with(JobExecutorLoggerInterface::class, JobExecutorStdoutLogger::class);
        $container->shouldReceive('make')
            ->once()
            ->with(JobExecutorProcess::class)
            ->andReturn($freshProcess);
        $container->shouldReceive('make')
            ->once()
            ->with(BeanCommandHandler::class, ['jobExecutorProcess' => $freshProcess])
            ->andReturn($freshHandler);

        $command = new JobCommand($staleHandler, m::mock(JobExecutorProcess::class), $container);
        $input = m::mock(InputInterface::class);
        $input->shouldReceive('getOptions')->once()->andReturn([
            'jobId' => null,
            'logId' => null,
            'handler' => 'demoHandler',
            'params' => 'p=1',
        ]);
        $ref = new ReflectionClass(HyperfCommand::class);
        $property = $ref->getProperty('input');
        $property->setAccessible(true);
        $property->setValue($command, $input);

        $command->handle();
        $this->addToAssertionCount(1);
    }

    private function createCommand(BeanCommandHandler $handler, JobExecutorProcess $process, int $logId): JobCommand
    {
        $command = new JobCommand($handler, $process, m::mock(Container::class));
        $input = m::mock(InputInterface::class);
        $input->shouldReceive('getOptions')->once()->andReturn([
            'jobId' => 1,
            'logId' => $logId,
            'handler' => null,
            'params' => null,
        ]);
        $ref = new ReflectionClass(HyperfCommand::class);
        $property = $ref->getProperty('input');
        $property->setAccessible(true);
        $property->setValue($command, $input);
        return $command;
    }
}
