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

use FilesystemIterator;
use Hyperf\XxlJob\Annotation\XxlJob;
use Hyperf\XxlJob\Config;
use Hyperf\XxlJob\Executor\ExecutorResolver;
use Hyperf\XxlJob\Executor\JobExecutorCoroutine;
use Hyperf\XxlJob\Executor\JobExecutorProcess;
use Hyperf\XxlJob\Executor\ScriptExecutor;
use Hyperf\XxlJob\Infrastructure\Engine\RuntimeEnvironment;
use Hyperf\XxlJob\Infrastructure\Os\ProcessInspector;
use Hyperf\XxlJob\Requests\RunRequest;
use Hyperf\XxlJob\Runtime\JobRunInfoStore;
use Hyperf\XxlJob\Runtime\RunningJobRegistry;
use Hyperf\XxlJob\Runtime\RuntimePaths;
use Mockery as m;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;

/**
 * @internal
 * @covers \Hyperf\XxlJob\Executor\ExecutorResolver
 */
class ExecutorResolverTest extends TestCase
{
    private string $directory;

    private Config $config;

    private RunningJobRegistry $registry;

    private JobRunInfoStore $store;

    private JobExecutorCoroutine $coroutineExecutor;

    private JobExecutorProcess $processExecutor;

    private ScriptExecutor $scriptExecutor;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/xxl_job_resolver_' . uniqid('', true);
        mkdir($this->directory, 0755, true);
        $this->config = new Config();
        $this->config->setLogFileDir($this->directory . DIRECTORY_SEPARATOR);
        $this->registry = new RunningJobRegistry();
        $this->store = new JobRunInfoStore(new RuntimePaths($this->config), new ProcessInspector());
        $this->coroutineExecutor = m::mock(JobExecutorCoroutine::class);
        $this->processExecutor = m::mock(JobExecutorProcess::class);
        $this->scriptExecutor = m::mock(ScriptExecutor::class);
    }

    protected function tearDown(): void
    {
        m::close();
        foreach (new FilesystemIterator($this->directory, FilesystemIterator::SKIP_DOTS) as $file) {
            unlink($file->getPathname());
        }
        rmdir($this->directory);
    }

    public function testResolveExecutionModePrecedence(): void
    {
        $this->config->setExecutionMode(XxlJob::COROUTINE);
        $env = new class(null) extends RuntimeEnvironment {
            public function defaultExecutionMode(): string
            {
                return XxlJob::PROCESS;
            }
        };
        $resolver = $this->createResolver($env);

        self::assertSame(XxlJob::PROCESS, $resolver->resolveExecutionMode(new XxlJob('demo', executionMode: XxlJob::PROCESS)));
        self::assertSame(XxlJob::COROUTINE, $resolver->resolveExecutionMode(new XxlJob('demo')));

        $this->config->setExecutionMode('');
        self::assertSame(XxlJob::PROCESS, $resolver->resolveExecutionMode(new XxlJob('demo')));
    }

    public function testResolveForJobUsesSharedExecutorType(): void
    {
        $resolver = $this->createResolver();
        self::assertNull($resolver->resolveForJob(1));

        $req = RunRequest::create(['jobId' => 1, 'logId' => 10]);
        $this->store->put($req, JobRunInfoStore::TYPE_COROUTINE);
        self::assertSame($this->coroutineExecutor, $resolver->resolveForJob(1));

        $this->store->put($req, JobRunInfoStore::TYPE_PROCESS);
        self::assertSame($this->processExecutor, $resolver->resolveForJob(1));

        $this->store->put($req, JobRunInfoStore::TYPE_SCRIPT);
        self::assertSame($this->scriptExecutor, $resolver->resolveForJob(1));
    }

    public function testResolveForJobFallsBackToLocalScriptRegistration(): void
    {
        $resolver = $this->createResolver();
        $this->registry->put(RunRequest::create(['jobId' => 2, 'logId' => 20, 'glueType' => 'GLUE_SHELL']));

        self::assertSame($this->scriptExecutor, $resolver->resolveForJob(2));
    }

    private function createResolver(?RuntimeEnvironment $env = null): ExecutorResolver
    {
        $container = m::mock(ContainerInterface::class);
        $container->shouldReceive('get')->with(JobExecutorCoroutine::class)->andReturn($this->coroutineExecutor);
        $container->shouldReceive('get')->with(JobExecutorProcess::class)->andReturn($this->processExecutor);
        $container->shouldReceive('get')->with(ScriptExecutor::class)->andReturn($this->scriptExecutor);

        return new ExecutorResolver(
            $this->config,
            $env ?? new RuntimeEnvironment(null),
            $this->registry,
            $this->store,
            $container,
        );
    }
}
