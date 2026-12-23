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

namespace HyperfTest\XxlJob\Infrastructure\Filesystem;

use Hyperf\XxlJob\Exception\XxlJobException;
use Hyperf\XxlJob\Infrastructure\Filesystem\FileLock;
use PHPUnit\Framework\TestCase;
use Swoole\Coroutine;

/**
 * @internal
 * @covers \Hyperf\XxlJob\Infrastructure\Filesystem\FileLock
 */
class FileLockTest extends TestCase
{
    private string $directory;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/xxl_job_lock_' . uniqid('', true);
        mkdir($this->directory, 0755, true);
    }

    protected function tearDown(): void
    {
        foreach (array_diff(scandir($this->directory) ?: [], ['.', '..']) as $file) {
            unlink($this->directory . DIRECTORY_SEPARATOR . $file);
        }
        if (is_dir($this->directory)) {
            rmdir($this->directory);
        }
    }

    public function testWithLockWaitsAndReleases(): void
    {
        $lockPath = $this->directory . '/test.lock';
        $handle = FileLock::acquire($lockPath);

        $released = false;
        Coroutine::create(static function () use ($handle, &$released): void {
            Coroutine::sleep(0.05);
            $released = true;
            FileLock::release($handle);
        });

        $result = FileLock::withLock($lockPath, static fn (): string => 'acquired');

        self::assertTrue($released);
        self::assertSame('acquired', $result);
    }

    public function testAcquireTimesOutWhenHeld(): void
    {
        $lockPath = $this->directory . '/busy.lock';
        $handle = FileLock::acquire($lockPath);
        try {
            $this->expectException(XxlJobException::class);
            $this->expectExceptionMessage('Timed out locking file: ' . $lockPath);
            FileLock::acquire($lockPath, 'c', 0.05);
        } finally {
            FileLock::release($handle);
        }
    }
}
