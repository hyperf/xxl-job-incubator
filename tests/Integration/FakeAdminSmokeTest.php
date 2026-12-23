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

namespace HyperfTest\XxlJob\Integration;

use Hyperf\Contract\StdoutLoggerInterface;
use Hyperf\Coroutine\Coroutine;
use Hyperf\Di\Container;
use Hyperf\Di\Definition\DefinitionSource;
use Hyperf\XxlJob\Api\ApiRequest;
use Hyperf\XxlJob\Api\CallbackMessage;
use Hyperf\XxlJob\Api\CallbackReporter;
use Hyperf\XxlJob\Config;
use Hyperf\XxlJob\Enum\ExecutorBlockStrategyEnum;
use Hyperf\XxlJob\Executor\ExecutorResolver;
use Hyperf\XxlJob\Executor\JobExecutorCoroutine;
use Hyperf\XxlJob\Executor\JobExecutorProcess;
use Hyperf\XxlJob\Executor\ScriptExecutor;
use Hyperf\XxlJob\Glue\GlueEnum;
use Hyperf\XxlJob\Glue\GlueHandlerManager;
use Hyperf\XxlJob\Glue\Handlers\ScriptHandler;
use Hyperf\XxlJob\Infrastructure\Engine\RuntimeEnvironment;
use Hyperf\XxlJob\Infrastructure\Os\ProcessInspector;
use Hyperf\XxlJob\Infrastructure\Os\ProcessTreeKiller;
use Hyperf\XxlJob\Logger\JobExecutorLoggerInterface;
use Hyperf\XxlJob\Requests\RunRequest;
use Hyperf\XxlJob\Runtime\DispatcherState;
use Hyperf\XxlJob\Runtime\JobRunInfoStore;
use Hyperf\XxlJob\Runtime\RunningJobRegistry;
use Hyperf\XxlJob\Runtime\RuntimePaths;
use Hyperf\XxlJob\Service\JobKiller;
use Hyperf\XxlJob\Service\JobSerialExecutionService;
use HyperfTest\XxlJob\Integration\FakeAdmin\FakeAdminServer;
use Mockery as m;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Hyperf\XxlJob\Executor\JobEventDispatcher;
use ReflectionClass;

/**
 * @internal
 */
#[Group('integration')]
class FakeAdminSmokeTest extends TestCase
{
    private FakeAdminServer $fakeAdmin;

    private string $directory;

    private Config $config;

    private RuntimePaths $paths;

    private ProcessInspector $inspector;

    private JobRunInfoStore $store;

    private RunningJobRegistry $registry;

    private JobSerialExecutionService $service;

    protected function setUp(): void
    {
        if (PHP_OS_FAMILY !== 'Linux' || ! is_dir('/proc')) {
            $this->markTestSkipped('Fake Admin integration tests require Linux /proc.');
        }
        if (trim((string) shell_exec('command -v bash')) === '') {
            $this->markTestSkipped('Fake Admin integration tests require bash.');
        }

        $this->fakeAdmin = new FakeAdminServer();
        $this->directory = sys_get_temp_dir() . '/xxl_job_integration_' . uniqid('', true);
        mkdir($this->directory, 0755, true);

        $this->config = new Config();
        $this->config->setEnable(true);
        $this->config->setAppName('xxl-job-test');
        $this->config->setAccessToken('test-token');
        $this->config->setBaseUri($this->fakeAdmin->url());
        $this->config->setServerUrlPath('');
        $this->config->setLogFileDir($this->directory . '/logs/');

        $this->paths = new RuntimePaths($this->config);
        $this->inspector = new ProcessInspector();
        $this->store = new JobRunInfoStore($this->paths, $this->inspector);
        $this->registry = new RunningJobRegistry();
        $this->service = $this->createService();
    }

    protected function tearDown(): void
    {
        $this->closeServiceChannels();
        if (isset($this->fakeAdmin)) {
            $this->fakeAdmin->stop();
        }
        if (isset($this->directory)) {
            $this->removeDirectory($this->directory);
        }
        m::close();
    }

    public function testRegistryAndRegistryRemoveReachFakeAdmin(): void
    {
        $apiRequest = new ApiRequest($this->config);
        $apiRequest->registry('xxl-job-test', 'http://127.0.0.1:19501/php-xxl-job/');
        $apiRequest->registryRemove('xxl-job-test', 'http://127.0.0.1:19501/php-xxl-job/');

        $requests = $this->fakeAdmin->requests();
        self::assertCount(2, $requests);
        self::assertSame('/api/registry', $requests[0]['path']);
        self::assertSame('/api/registryRemove', $requests[1]['path']);
        foreach ($requests as $request) {
            self::assertSame('test-token', $request['headers']['xxl-job-access-token'] ?? null);
            self::assertSame('xxl-job-test', $request['headers']['xxl-job-appname'] ?? null);
            self::assertSame('EXECUTOR', $request['body']['registryGroup'] ?? null);
            self::assertSame('xxl-job-test', $request['body']['registryKey'] ?? null);
            self::assertSame('http://127.0.0.1:19501/php-xxl-job/', $request['body']['registryValue'] ?? null);
        }
    }

    public function testShellJobSuccessCallbacksToFakeAdmin(): void
    {
        $request = $this->createRunRequest(1, 100, GlueEnum::GLUE_SHELL, "#!/bin/bash\necho hello\n");

        $this->service->handle($request);

        $callback = $this->fakeAdmin->waitForCallback(100, 8.0);
        self::assertNotNull($callback, 'Fake Admin did not receive the success callback.');
        self::assertSame(200, $callback['handleCode'] ?? null);
        self::assertSame('', (string) ($callback['handleMsg'] ?? ''));
        self::assertFileDoesNotExist($this->paths->runInfoFile(1));
    }

    public function testTimeoutKillsProcessTreeAndCallbacksFailure(): void
    {
        $pidFile = $this->directory . '/child.pid';
        $script = sprintf("#!/bin/bash\nsleep 30 &\necho \$! > %s\nwait\n", escapeshellarg($pidFile));
        $request = $this->createRunRequest(2, 101, GlueEnum::GLUE_SHELL, $script);
        $request = RunRequest::create(array_merge($request->jsonSerialize(), ['executorTimeout' => 1]));
        $childPid = 0;
        try {
            $this->service->handle($request);

            $callback = $this->fakeAdmin->waitForCallback(101, 8.0);
            self::assertNotNull($callback, 'Fake Admin did not receive the timeout callback.');
            self::assertSame(500, $callback['handleCode'] ?? null);
            self::assertSame(CallbackMessage::KILLED_RUNNING, $callback['handleMsg'] ?? null);

            $childPid = (int) trim((string) @file_get_contents($pidFile));
            self::assertGreaterThan(0, $childPid);
            self::assertNull($this->inspector->readStartTime($childPid), 'Timed-out script left a descendant process behind.');
            self::assertFileDoesNotExist($this->paths->runInfoFile(2));
        } finally {
            if ($childPid > 0 && $this->inspector->readStartTime($childPid) !== null) {
                posix_kill($childPid, 9);
            }
        }
    }

    private function createService(): JobSerialExecutionService
    {
        $stdoutLogger = m::mock(StdoutLoggerInterface::class)->shouldIgnoreMissing();
        $jobLogger = m::mock(JobExecutorLoggerInterface::class)->shouldIgnoreMissing();
        $eventDispatcher = m::mock(JobEventDispatcher::class);
        $eventDispatcher->shouldReceive('dispatch')->andReturnUsing(static fn (object $event): object => $event);

        $callbackReporter = new CallbackReporter(new ApiRequest($this->config), $stdoutLogger);
        $container = new Container(new DefinitionSource([]));
        $scriptExecutor = new ScriptExecutor(
            $container,
            $stdoutLogger,
            $callbackReporter,
            $jobLogger,
            $this->config,
            $eventDispatcher,
            $this->registry,
            $this->store,
            new ProcessTreeKiller($this->inspector, new RuntimeEnvironment(null)),
        );
        $scriptHandler = new ScriptHandler($this->paths, $scriptExecutor);
        $container->set(ScriptHandler::class, $scriptHandler);
        $container->set(ScriptExecutor::class, $scriptExecutor);

        $glueHandlerManager = new GlueHandlerManager($container, $this->registry);
        $executorResolver = new ExecutorResolver(
            $this->registry,
            $this->store,
            m::mock(JobExecutorCoroutine::class),
            m::mock(JobExecutorProcess::class),
            $scriptExecutor,
        );
        $jobKiller = new JobKiller($executorResolver, $this->registry, $this->store);

        return new JobSerialExecutionService(
            $glueHandlerManager,
            $callbackReporter,
            $jobKiller,
            $this->registry,
            $this->store,
            new DispatcherState(),
            $stdoutLogger,
        );
    }

    private function createRunRequest(int $jobId, int $logId, string $glueType, string $glueSource): RunRequest
    {
        return RunRequest::create([
            'jobId' => $jobId,
            'logId' => $logId,
            'logDateTime' => 123456,
            'glueType' => $glueType,
            'glueSource' => $glueSource,
            'executorBlockStrategy' => ExecutorBlockStrategyEnum::SERIAL_EXECUTION,
        ]);
    }

    private function closeServiceChannels(): void
    {
        if (! isset($this->service)) {
            return;
        }
        $serviceRef = new ReflectionClass($this->service);
        foreach (['serialQueue', 'coverEarlyQueue'] as $propertyName) {
            $property = $serviceRef->getProperty($propertyName);
            $property->setAccessible(true);
            $queue = $property->getValue($this->service);
            if (! is_object($queue)) {
                continue;
            }
            $channelsProperty = (new ReflectionClass($queue))->getProperty('channels');
            $channelsProperty->setAccessible(true);
            foreach ($channelsProperty->getValue($queue) as $channel) {
                if (is_object($channel) && method_exists($channel, 'close')) {
                    $channel->close();
                }
            }
        }
        Coroutine::sleep(0.05);
    }

    private function removeDirectory(string $path): void
    {
        if (! is_dir($path)) {
            return;
        }
        foreach (scandir($path) ?: [] as $item) {
            if ($item === '.' || $item === '..') {
                continue;
            }
            $target = $path . DIRECTORY_SEPARATOR . $item;
            is_dir($target) ? $this->removeDirectory($target) : @unlink($target);
        }
        @rmdir($path);
    }
}
