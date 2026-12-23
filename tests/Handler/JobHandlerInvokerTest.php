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

namespace HyperfTest\XxlJob\Handler;

use Hyperf\XxlJob\Handler\JobHandlerDefinition;
use Hyperf\XxlJob\Handler\JobHandlerInvoker;
use Hyperf\XxlJob\Requests\RunRequest;
use Mockery as m;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;

/**
 * @internal
 * @covers \Hyperf\XxlJob\Handler\JobHandlerInvoker
 */
class JobHandlerInvokerTest extends TestCase
{
    protected function tearDown(): void
    {
        m::close();
    }

    public function testInvokesInitMethodAndDestroyInOrder(): void
    {
        $handler = new class {
            public array $calls = [];

            public function init(RunRequest $req): void
            {
                $this->calls[] = 'init:' . $req->getLogId();
            }

            public function handle(RunRequest $req): void
            {
                $this->calls[] = 'handle:' . $req->getLogId();
            }

            public function destroy(RunRequest $req): void
            {
                $this->calls[] = 'destroy:' . $req->getLogId();
            }
        };
        $container = m::mock(ContainerInterface::class);
        $container->shouldReceive('get')->once()->with($handler::class)->andReturn($handler);

        $invoker = new JobHandlerInvoker($container);
        $definition = new JobHandlerDefinition($handler::class, 'handle', 'init', 'destroy', 'coroutine');
        $callable = $invoker->createCallable($definition);
        $callable(RunRequest::create(['jobId' => 1, 'logId' => 55]));

        self::assertSame(['init:55', 'handle:55', 'destroy:55'], $handler->calls);
    }
}
