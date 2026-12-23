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

namespace HyperfTest\XxlJob\Executor;

use Hyperf\XxlJob\Executor\JobEventDispatcher;
use Mockery as m;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\EventDispatcher\EventDispatcherInterface;
use stdClass;

/**
 * @internal
 * @covers \Hyperf\XxlJob\Executor\JobEventDispatcher
 */
class JobEventDispatcherTest extends TestCase
{
    protected function tearDown(): void
    {
        m::close();
    }

    public function testDefersAndCachesEventDispatcherResolution(): void
    {
        $inner = m::mock(EventDispatcherInterface::class);
        $first = new stdClass();
        $second = new stdClass();
        $inner->shouldReceive('dispatch')->once()->with($first)->andReturn($first);
        $inner->shouldReceive('dispatch')->once()->with($second)->andReturn($second);

        $container = m::mock(ContainerInterface::class);
        $container->shouldReceive('get')
            ->once()
            ->with(EventDispatcherInterface::class)
            ->andReturn($inner);

        $dispatcher = new JobEventDispatcher($container);
        self::assertInstanceOf(EventDispatcherInterface::class, $dispatcher);

        self::assertSame($first, $dispatcher->dispatch($first));
        self::assertSame($second, $dispatcher->dispatch($second));
    }

    public function testConstructionDoesNotResolveEventDispatcher(): void
    {
        $container = m::mock(ContainerInterface::class);
        $container->shouldNotReceive('get');

        $dispatcher = new JobEventDispatcher($container);
        self::assertInstanceOf(EventDispatcherInterface::class, $dispatcher);
    }
}
