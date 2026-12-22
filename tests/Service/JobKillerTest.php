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

use FilesystemIterator;
use Hyperf\XxlJob\Config;
use Hyperf\XxlJob\Executor\ExecutorResolver;
use Hyperf\XxlJob\Executor\JobExecutorInterface;
use Hyperf\XxlJob\Infrastructure\Os\ProcessInspector;
use Hyperf\XxlJob\Requests\RunRequest;
use Hyperf\XxlJob\Runtime\JobRunInfoStore;
use Hyperf\XxlJob\Runtime\RunningJobRegistry;
use Hyperf\XxlJob\Runtime\RuntimePaths;
use Hyperf\XxlJob\Service\JobKiller;
use Mockery as m;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 * @covers \Hyperf\XxlJob\Service\JobKiller
 */
class JobKillerTest extends TestCase
{
    private string $directory;

    private RunningJobRegistry $registry;

    private JobRunInfoStore $store;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/xxl_job_killer_' . uniqid('', true);
        mkdir($this->directory, 0755, true);
        $config = new Config();
        $config->setLogFileDir($this->directory . DIRECTORY_SEPARATOR);
        $this->registry = new RunningJobRegistry();
        $this->store = new JobRunInfoStore(new RuntimePaths($config), new ProcessInspector());
    }

    protected function tearDown(): void
    {
        m::close();
        foreach (new FilesystemIterator($this->directory, FilesystemIterator::SKIP_DOTS) as $file) {
            unlink($file->getPathname());
        }
        rmdir($this->directory);
    }

    public function testReturnsImmediatelyWhenNoLocalOrSharedState(): void
    {
        $resolver = m::mock(ExecutorResolver::class);
        $resolver->shouldNotReceive('resolveForJob');
        $killer = new JobKiller($resolver, $this->registry, $this->store);

        self::assertFalse($killer->isRun(1));
        self::assertTrue($killer->kill(1, 100, 'stop'));
    }

    public function testDelegatesToResolvedExecutor(): void
    {
        $this->store->put(RunRequest::create(['jobId' => 1, 'logId' => 100]), JobRunInfoStore::TYPE_SCRIPT);
        $executor = m::mock(JobExecutorInterface::class);
        $executor->shouldReceive('isRun')->once()->with(1)->andReturnTrue();
        $executor->shouldReceive('kill')->once()->with(1, 100, 'stop')->andReturnTrue();
        $resolver = m::mock(ExecutorResolver::class);
        $resolver->shouldReceive('resolveForJob')->twice()->with(1)->andReturn($executor);

        $killer = new JobKiller($resolver, $this->registry, $this->store);

        self::assertTrue($killer->isRun(1));
        self::assertTrue($killer->kill(1, 100, 'stop'));
    }
}
