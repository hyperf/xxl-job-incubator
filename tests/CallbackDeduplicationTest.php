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

use Composer\Autoload\ClassLoader;
use FilesystemIterator;
use GuzzleHttp\Psr7\Response;
use Hyperf\Contract\StdoutLoggerInterface;
use Hyperf\XxlJob\Api\ApiRequest;
use Hyperf\XxlJob\Api\CallbackMessage;
use Hyperf\XxlJob\Api\CallbackReporter;
use Hyperf\XxlJob\Config;
use Hyperf\XxlJob\Exception\XxlJobException;
use Hyperf\XxlJob\Executor\JobExecutorCoroutine;
use Hyperf\XxlJob\Executor\JobExecutorProcess;
use Hyperf\XxlJob\Infrastructure\Engine\RuntimeEnvironment;
use Hyperf\XxlJob\Infrastructure\Os\ProcessInspector;
use Hyperf\XxlJob\Infrastructure\Os\ProcessTreeKiller;
use Hyperf\XxlJob\Logger\JobExecutorLoggerInterface;
use Hyperf\XxlJob\Requests\RunRequest;
use Hyperf\XxlJob\Runtime\JobRunInfoStore;
use Hyperf\XxlJob\Runtime\RunningJobRegistry;
use Hyperf\XxlJob\Runtime\RuntimePaths;
use Mockery as m;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\EventDispatcher\EventDispatcherInterface;
use ReflectionClass;
use RuntimeException;
use Swoole\Coroutine;

/**
 * @internal
 * @covers \Hyperf\XxlJob\Api\ApiRequest
 * @covers \Hyperf\XxlJob\Api\JobCallbackGuard
 */
class CallbackDeduplicationTest extends TestCase
{
    private Config $config;

    private string $directory;

    private RunningJobRegistry $registry;

    private JobRunInfoStore $store;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/xxl_job_callback_' . uniqid('', true);
        mkdir($this->directory, 0755, true);
        $this->config = new Config();
        $this->config->setLogFileDir($this->directory . '/logs/');
        $this->registry = new RunningJobRegistry();
        $this->store = new JobRunInfoStore(new RuntimePaths($this->config), new ProcessInspector());
    }

    protected function tearDown(): void
    {
        m::close();
        $remove = function (string $path) use (&$remove): void {
            if (! is_dir($path)) {
                return;
            }
            foreach (new FilesystemIterator($path, FilesystemIterator::SKIP_DOTS) as $file) {
                $file->isDir() ? $remove($file->getPathname()) : unlink($file->getPathname());
            }
            rmdir($path);
        };
        $remove($this->directory);
    }

    public function testCallbackIsDeduplicatedAcrossApiInstances(): void
    {
        $response = new Response(200, [], '{"code":200}');
        $first = m::mock(ApiRequest::class, [$this->config])->makePartial();
        $first->shouldReceive('request')->once()->andReturn($response);
        $second = m::mock(ApiRequest::class, [$this->config])->makePartial();
        $second->shouldNotReceive('request');

        self::assertSame($response, $first->callback(100, 123456, 500, 'first'));
        self::assertNull($second->callback(100, 123456, 500, 'duplicate'));
    }

    public function testFailedCallbackCanBeRetried(): void
    {
        $response = new Response(200, [], '{"code":200}');
        $attempts = 0;
        $api = m::mock(ApiRequest::class, [$this->config])->makePartial();
        $api->shouldReceive('request')->twice()->andReturnUsing(static function () use (&$attempts, $response) {
            ++$attempts;
            if ($attempts === 1) {
                throw new RuntimeException('admin unavailable');
            }
            return $response;
        });

        try {
            $api->callback(100, 123456, 500, 'failure');
            self::fail('Expected the first callback attempt to fail.');
        } catch (RuntimeException $exception) {
            self::assertSame('admin unavailable', $exception->getMessage());
        }
        self::assertSame($response, $api->callback(100, 123456, 500, 'retry'));
        self::assertNull($api->callback(100, 123456, 500, 'duplicate'));
        self::assertSame(2, $attempts);
    }

    public function testBusinessErrorResponseDoesNotMarkCallbackDone(): void
    {
        $success = new Response(200, [], '{"code":200}');
        $attempts = 0;
        $api = m::mock(ApiRequest::class, [$this->config])->makePartial();
        $api->shouldReceive('request')->twice()->andReturnUsing(static function () use (&$attempts, $success) {
            ++$attempts;
            if ($attempts === 1) {
                return new Response(200, [], '{"code":500,"msg":"db error"}');
            }
            return $success;
        });

        try {
            $api->callback(101, 123456, 200);
            self::fail('Expected business error callback to throw.');
        } catch (XxlJobException $exception) {
            self::assertStringContainsString('code 500', $exception->getMessage());
        }
        self::assertSame($success, $api->callback(101, 123456, 200));
        self::assertNull($api->callback(101, 123456, 200));
        self::assertSame(2, $attempts);
    }

    public function testEmptyResponseDoesNotMarkCallbackDone(): void
    {
        $success = new Response(200, [], '{"code":200}');
        $attempts = 0;
        $api = m::mock(ApiRequest::class, [$this->config])->makePartial();
        $api->shouldReceive('request')->twice()->andReturnUsing(static function () use (&$attempts, $success) {
            ++$attempts;
            if ($attempts === 1) {
                return new Response(200, [], '');
            }
            return $success;
        });

        try {
            $api->callback(103, 123456, 200);
            self::fail('Expected empty callback response to throw.');
        } catch (XxlJobException $exception) {
            self::assertStringContainsString('empty response', $exception->getMessage());
        }
        self::assertSame($success, $api->callback(103, 123456, 200));
        self::assertNull($api->callback(103, 123456, 200));
        self::assertSame(2, $attempts);
    }

    public function testCallbackGuardWorksWithoutTrailingSlashInLogFileDir(): void
    {
        $config = new Config();
        $config->setLogFileDir($this->directory . '/logs_no_slash');
        $response = new Response(200, [], '{"code":200}');
        $api = m::mock(ApiRequest::class, [$config])->makePartial();
        $api->shouldReceive('request')->once()->andReturn($response);

        self::assertSame($response, $api->callback(102, 123456, 200));
        self::assertFileExists($this->directory . '/logs_no_slash/logId_102.callback');
        self::assertNull($api->callback(102, 123456, 200));
    }

    public function testBatchFailureBlocksLateSuccessCallback(): void
    {
        $api = m::mock(ApiRequest::class, [$this->config])->makePartial();
        $api->shouldReceive('request')->once()->andReturn(new Response(200, [], '{"code":200}'));

        $api->multipleCallback([
            ['logId' => 100, 'logDateTime' => 123456],
        ], 500, 'dispatcher shutdown');
        $lateResult = $api->callback(100, 123456, 200, 'late success');

        self::assertNull($lateResult);
    }

    public function testCoroutineKillKeepsOneDedicatedCallback(): void
    {
        $stdoutLogger = m::mock(StdoutLoggerInterface::class)->shouldIgnoreMissing();
        $api = m::mock(ApiRequest::class, [$this->config])->makePartial();
        $api->shouldReceive('request')
            ->once()
            ->with('POST', '/api/callback', m::on(static function (array $options): bool {
                return $options['json']['callbackList'][0]['handleMsg'] === CallbackMessage::KILLED_RUNNING;
            }))
            ->andReturn(new Response(200, [], '{"code":200}'));
        $executor = new JobExecutorCoroutine(
            $this->createContainer(),
            $stdoutLogger,
            new CallbackReporter($api, $stdoutLogger),
            m::mock(JobExecutorLoggerInterface::class)->shouldIgnoreMissing(),
            $this->config,
            $this->createEventDispatcher(),
            $this->registry,
            $this->store,
            new RuntimeEnvironment(null),
        );
        $request = $this->createRunRequest(1);
        $this->registry->put($request);

        $executor->run($request, static function (): void {
            Coroutine::sleep(3);
        });
        Coroutine::sleep(2.5);

        self::assertFalse($this->registry->has(1));
        $this->addToAssertionCount(1);
    }

    public function testParentSkipsFailureCallbackAfterChildReported(): void
    {
        $autoload = dirname((new ReflectionClass(ClassLoader::class))->getFileName(), 2) . '/autoload.php';
        $packageSrc = dirname(__DIR__) . '/src/';
        $childLog = $this->directory . '/child.log';
        $code = sprintf(
            '$loader = require %s; $loader->setPsr4("Hyperf\\\XxlJob\\\", [%s]); '
            . '! defined("BASE_PATH") && define("BASE_PATH", %s); '
            . '$config = new \Hyperf\XxlJob\Config(); $config->setLogFileDir(%s); '
            . '$api = new class($config) extends \Hyperf\XxlJob\Api\ApiRequest { '
            . 'public function request(string $method, string $uri, array $options = []): \Psr\Http\Message\ResponseInterface { '
            . 'file_put_contents(%s, "child-callback", FILE_APPEND); return new \GuzzleHttp\Psr7\Response(200, [], \'{"code":200}\'); '
            . '} }; $api->callback(100, 123456, 500, "child failed"); exit(1);',
            var_export($autoload, true),
            var_export($packageSrc, true),
            var_export($this->directory, true),
            var_export($this->config->getLogFileDir(), true),
            var_export($childLog, true),
        );
        $this->config->setStartCommand([PHP_BINARY, '-r', $code, '--']);
        $stdoutLogger = m::mock(StdoutLoggerInterface::class)->shouldIgnoreMissing();
        $api = m::mock(ApiRequest::class, [$this->config])->makePartial();
        $api->shouldNotReceive('request');
        $executor = new JobExecutorProcess(
            $this->createContainer(),
            $stdoutLogger,
            new CallbackReporter($api, $stdoutLogger),
            m::mock(JobExecutorLoggerInterface::class)->shouldIgnoreMissing(),
            $this->config,
            $this->createEventDispatcher(),
            $this->registry,
            $this->store,
            new ProcessTreeKiller(new ProcessInspector(), new RuntimeEnvironment(null)),
        );
        $request = $this->createRunRequest(0);
        $this->registry->put($request);

        $executor->executeCommand($request);
        $this->waitForCompletion();

        self::assertSame('child-callback', file_get_contents($childLog));
        self::assertFileDoesNotExist($this->config->getLogFileDir() . 'jobId_1.info');
    }

    private function createContainer(): ContainerInterface
    {
        $container = m::mock(ContainerInterface::class);
        $container->shouldReceive('has')->andReturnFalse();
        return $container;
    }

    private function createEventDispatcher(): EventDispatcherInterface
    {
        $events = m::mock(EventDispatcherInterface::class);
        $events->shouldReceive('dispatch')->andReturnUsing(static fn (object $event): object => $event);
        return $events;
    }

    private function createRunRequest(int $timeout): RunRequest
    {
        return RunRequest::create([
            'jobId' => 1,
            'logId' => 100,
            'logDateTime' => 123456,
            'executorTimeout' => $timeout,
            'executorHandler' => 'demo',
        ]);
    }

    private function waitForCompletion(): void
    {
        $deadline = microtime(true) + 6;
        while ($this->registry->has(1) && microtime(true) < $deadline) {
            Coroutine::sleep(0.01);
        }
        self::assertFalse($this->registry->has(1));
    }
}
