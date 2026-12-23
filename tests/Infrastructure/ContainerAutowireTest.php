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

use Hyperf\Contract\ConfigInterface;
use Hyperf\Contract\StdoutLoggerInterface;
use Hyperf\Di\Container;
use Hyperf\Di\Definition\DefinitionSource;
use Hyperf\Event\EventDispatcherFactory;
use Hyperf\Event\ListenerProviderFactory;
use Hyperf\HttpServer\Router\DispatcherFactory;
use Hyperf\XxlJob\Api\ApiRequest;
use Hyperf\XxlJob\Api\CallbackReporter;
use Hyperf\XxlJob\Api\JobCallbackGuard;
use Hyperf\XxlJob\Command\JobCommand;
use Hyperf\XxlJob\ConfigProvider;
use Hyperf\XxlJob\Executor\ExecutorResolver;
use Hyperf\XxlJob\Executor\JobEventDispatcher;
use Hyperf\XxlJob\Executor\JobExecutorCoroutine;
use Hyperf\XxlJob\Executor\JobExecutorProcess;
use Hyperf\XxlJob\Executor\ScriptExecutor;
use Hyperf\XxlJob\Glue\GlueHandlerManager;
use Hyperf\XxlJob\Listener\BootAppRouteListener;
use Hyperf\XxlJob\Listener\MainWorkerStartListener;
use Hyperf\XxlJob\Listener\OnPipeMessageListener;
use Hyperf\XxlJob\Listener\OnShutdownListener;
use Hyperf\XxlJob\Logger\JobExecutorLoggerInterface;
use Hyperf\XxlJob\Process\JobDispatcherProcess;
use Hyperf\XxlJob\Service\JobKiller;
use Hyperf\XxlJob\Service\JobSerialExecutionService;
use Hyperf\XxlJob\Service\JobService;
use Mockery as m;
use PHPUnit\Framework\TestCase;
use Psr\EventDispatcher\EventDispatcherInterface;
use Psr\EventDispatcher\ListenerProviderInterface;
use ReflectionProperty;

/**
 * @internal
 * @coversNothing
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
        $container->set(JobExecutorLoggerInterface::class, m::mock(JobExecutorLoggerInterface::class));

        $classes = [
            JobEventDispatcher::class,
            ExecutorResolver::class,
            GlueHandlerManager::class,
            CallbackReporter::class,
            JobKiller::class,
            JobSerialExecutionService::class,
            JobService::class,
            JobCommand::class,
            OnPipeMessageListener::class,
            MainWorkerStartListener::class,
            OnShutdownListener::class,
        ];

        foreach ($classes as $class) {
            self::assertInstanceOf($class, $container->get($class), sprintf('%s should be autowired.', $class));
        }
    }

    public function testEventDispatcherAndListenersHaveNoCircularDependency(): void
    {
        $providerConfig = (new ConfigProvider())();
        $dependencies = array_merge($providerConfig['dependencies'], [
            ListenerProviderInterface::class => ListenerProviderFactory::class,
            EventDispatcherInterface::class => EventDispatcherFactory::class,
        ]);
        $container = new Container(new DefinitionSource($dependencies));
        $configData = [
            'listeners' => $providerConfig['listeners'],
            'xxl_job' => [
                'enable' => false,
            ],
        ];
        $config = m::mock(ConfigInterface::class);
        $config->shouldReceive('has')->andReturnUsing(
            static fn (string $key): bool => array_key_exists($key, $configData)
        );
        $config->shouldReceive('get')->andReturnUsing(
            static fn (string $key, mixed $default = null) => $configData[$key] ?? $default
        );
        $container->set(ConfigInterface::class, $config);
        $container->set(StdoutLoggerInterface::class, m::mock(StdoutLoggerInterface::class)->shouldIgnoreMissing());
        $container->set(DispatcherFactory::class, m::mock(DispatcherFactory::class));

        $dispatcher = $container->get(EventDispatcherInterface::class);
        self::assertInstanceOf(EventDispatcherInterface::class, $dispatcher);

        // 模拟 BootProcessListener 在 Master 进程检查进程开关，不应提前拉起执行器树
        $process = $container->get(JobDispatcherProcess::class);
        self::assertFalse($process->isEnable(null));

        // Listener 与禁用态 Process 初始化阶段不应提前拉起执行器树与日志器
        $resolvedEntries = $this->resolvedEntries($container);
        self::assertArrayHasKey(BootAppRouteListener::class, $resolvedEntries);
        self::assertArrayHasKey(OnPipeMessageListener::class, $resolvedEntries);
        self::assertArrayHasKey(JobDispatcherProcess::class, $resolvedEntries);
        self::assertArrayNotHasKey(JobSerialExecutionService::class, $resolvedEntries);
        self::assertArrayNotHasKey(ExecutorResolver::class, $resolvedEntries);
        self::assertArrayNotHasKey(JobExecutorCoroutine::class, $resolvedEntries);
        self::assertArrayNotHasKey(JobExecutorProcess::class, $resolvedEntries);
        self::assertArrayNotHasKey(ScriptExecutor::class, $resolvedEntries);
        self::assertArrayNotHasKey(JobExecutorLoggerInterface::class, $resolvedEntries);

        // ApiRequest 通过 Factory 显式注入容器里的 JobCallbackGuard 单例，而非被可选参数跳过
        $apiRequest = $container->get(ApiRequest::class);
        $guardProperty = new ReflectionProperty($apiRequest, 'callbackGuard');
        $guardProperty->setAccessible(true);
        self::assertSame($container->get(JobCallbackGuard::class), $guardProperty->getValue($apiRequest));

        // 运行期按需解析执行器树也不应形成循环依赖
        self::assertInstanceOf(ExecutorResolver::class, $container->get(ExecutorResolver::class));
        self::assertInstanceOf(JobSerialExecutionService::class, $container->get(JobSerialExecutionService::class));
    }

    /**
     * @return array<string, mixed>
     */
    private function resolvedEntries(Container $container): array
    {
        $property = new ReflectionProperty($container, 'resolvedEntries');
        $property->setAccessible(true);
        return $property->getValue($container);
    }
}
