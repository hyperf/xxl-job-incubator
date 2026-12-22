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

namespace HyperfTest\XxlJob\Runtime;

use FilesystemIterator;
use Hyperf\XxlJob\Config;
use Hyperf\XxlJob\Infrastructure\Os\ProcessInspector;
use Hyperf\XxlJob\Requests\RunRequest;
use Hyperf\XxlJob\Runtime\JobRunInfoStore;
use Hyperf\XxlJob\Runtime\RuntimePaths;
use PHPUnit\Framework\TestCase;
use Swoole\Coroutine;

/**
 * @internal
 * @covers \Hyperf\XxlJob\Runtime\JobRunInfoStore
 */
class JobRunInfoStoreTest extends TestCase
{
    private Config $config;

    private RuntimePaths $paths;

    private JobRunInfoStore $store;

    private string $directory;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/xxl_job_info_' . uniqid('', true);
        mkdir($this->directory, 0755, true);
        $this->config = new Config();
        $this->config->setLogFileDir($this->directory . DIRECTORY_SEPARATOR);
        $this->paths = new RuntimePaths($this->config);
        $this->store = new JobRunInfoStore($this->paths, new ProcessInspector());
    }

    protected function tearDown(): void
    {
        foreach (new FilesystemIterator($this->directory, FilesystemIterator::SKIP_DOTS) as $file) {
            unlink($file->getPathname());
        }
        rmdir($this->directory);
    }

    public function testConditionalRemoveKeepsNewLogId(): void
    {
        $this->store->put($this->createRunRequest(100), JobRunInfoStore::TYPE_PROCESS);
        $this->store->put($this->createRunRequest(200), JobRunInfoStore::TYPE_PROCESS);

        $this->store->remove(1, 100);

        self::assertSame(200, $this->store->get(1)['logId']);
        self::assertFileExists($this->store->getFilePath(1));
    }

    public function testGetFilePathNormalizesDirectoryWithoutTrailingSlash(): void
    {
        $config = new Config();
        $config->setLogFileDir($this->directory);
        $store = new JobRunInfoStore(new RuntimePaths($config), new ProcessInspector());

        self::assertSame($this->directory . DIRECTORY_SEPARATOR . 'jobId_7.info', $store->getFilePath(7));
    }

    public function testWithLockWaitsNonBlockingUntilReleased(): void
    {
        $lockPath = $this->store->getFilePath(1) . '.lock';
        $handle = fopen($lockPath, 'c');
        self::assertNotFalse($handle);
        self::assertTrue(flock($handle, LOCK_EX | LOCK_NB));

        $released = false;
        Coroutine::create(static function () use ($handle, &$released): void {
            Coroutine::sleep(0.05);
            $released = true;
            flock($handle, LOCK_UN);
            fclose($handle);
        });

        $this->store->put($this->createRunRequest(300), JobRunInfoStore::TYPE_COROUTINE);

        self::assertTrue($released);
        self::assertSame(300, $this->store->get(1)['logId']);
    }

    public function testUsesInjectedProcessInspectorForPidIdentity(): void
    {
        $inspector = new class extends ProcessInspector {
            public array $startTimes = [];

            public function readStartTime(?int $pid): ?int
            {
                return $pid === null ? null : ($this->startTimes[$pid] ?? null);
            }
        };
        $ownerPid = getmypid();
        self::assertIsInt($ownerPid);
        $inspector->startTimes = [
            $ownerPid => 1111,
            4321 => 2222,
        ];

        $store = new JobRunInfoStore($this->paths, $inspector);
        $store->put($this->createRunRequest(400), JobRunInfoStore::TYPE_SCRIPT, 4321);
        $info = $store->get(1);

        self::assertSame(JobRunInfoStore::TYPE_SCRIPT, $info['executorType']);
        self::assertSame(1111, $info['ownerStartTime']);
        self::assertSame(2222, $info['pidStartTime']);
        self::assertTrue($store->isRun($info));

        // 模拟 PID 被复用后启动时间变化
        $inspector->startTimes[4321] = 3333;
        self::assertFalse($store->isRun($info));
        self::assertTrue($store->hasLiveProcess($info));
    }

    private function createRunRequest(int $logId = 100): RunRequest
    {
        return RunRequest::create([
            'jobId' => 1,
            'logId' => $logId,
            'logDateTime' => 123456,
            'executorHandler' => 'demo',
        ]);
    }
}
