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

namespace HyperfTest\XxlJob\Infrastructure;

use Hyperf\Contract\StdoutLoggerInterface;
use Hyperf\Di\Container;
use Hyperf\Di\Definition\DefinitionSource;
use Hyperf\XxlJob\Api\CallbackReporter;
use Hyperf\XxlJob\Executor\ExecutorResolver;
use Hyperf\XxlJob\Glue\GlueHandlerManager;
use Hyperf\XxlJob\Listener\MainWorkerStartListener;
use Hyperf\XxlJob\Listener\OnPipeMessageListener;
use Hyperf\XxlJob\Listener\OnShutdownListener;
use Hyperf\XxlJob\Service\JobKiller;
use Hyperf\XxlJob\Service\JobSerialExecutionService;
use Hyperf\XxlJob\Service\JobService;
use Mockery as m;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 */
class ContainerAutowireTest extends TestCase
{
    protected function tearDown(): void
    {
        m::close();
    }

    public function testCoreServicesCanBeAutowiredByContainer(): void
    {
        $container = new Container(new DefinitionSource([]));
        $container->set(StdoutLoggerInterface::class, m::mock(StdoutLoggerInterface::class));

        $classes = [
            ExecutorResolver::class,
            GlueHandlerManager::class,
            CallbackReporter::class,
            JobKiller::class,
            JobSerialExecutionService::class,
            JobService::class,
            OnPipeMessageListener::class,
            MainWorkerStartListener::class,
            OnShutdownListener::class,
        ];

        foreach ($classes as $class) {
            self::assertInstanceOf($class, $container->get($class), sprintf('%s should be autowired.', $class));
        }
    }
}
