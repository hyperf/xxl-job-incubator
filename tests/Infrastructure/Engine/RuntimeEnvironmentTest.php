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

namespace HyperfTest\XxlJob\Infrastructure\Engine;

use Hyperf\Di\Container;
use Hyperf\Di\Definition\DefinitionSource;
use Hyperf\XxlJob\Infrastructure\Engine\RuntimeEnvironment;
use Mockery as m;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use ReflectionProperty;
use stdClass;
use Swoole\Server;

/**
 * @internal
 * @covers \Hyperf\XxlJob\Infrastructure\Engine\RuntimeEnvironment
 */
class RuntimeEnvironmentTest extends TestCase
{
    protected function tearDown(): void
    {
        m::close();
    }

    public function testHasNoDispatcherProcessForCoroutineServer(): void
    {
        $container = m::mock(ContainerInterface::class);
        $container->shouldReceive('get')->with(Server::class)->andReturn(new stdClass());
        $env = new RuntimeEnvironment($container);

        self::assertFalse($env->hasDispatcherProcess());
        self::assertSame(-1, $env->currentWorkerId());
    }

    public function testDefaultExecutionModeFollowsEngine(): void
    {
        $env = new RuntimeEnvironment(null);

        $expected = $env->isSwoole() ? 'process' : 'coroutine';
        self::assertSame($expected, $env->defaultExecutionMode());
    }

    public function testContainerIsInjectedByDi(): void
    {
        $container = new Container(new DefinitionSource([]));
        $env = $container->get(RuntimeEnvironment::class);
        $property = new ReflectionProperty(RuntimeEnvironment::class, 'container');
        $property->setAccessible(true);

        self::assertSame($container, $property->getValue($env));
    }
}
