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

namespace Hyperf\XxlJob\Infrastructure\Filesystem;

use Hyperf\Coroutine\Coroutine;
use Hyperf\XxlJob\Exception\XxlJobException;
use Throwable;

/**
 * @internal
 */
class FileLock
{
    /**
     * @return resource
     */
    public static function acquire(string $path, string $mode = 'c', float $timeoutSeconds = 15.0)
    {
        $directory = dirname($path);
        if (! is_dir($directory) && ! @mkdir($directory, 0755, true) && ! is_dir($directory)) {
            throw new XxlJobException(sprintf('Failed to create lock directory: %s.', $directory));
        }

        $handle = @fopen($path, $mode);
        if ($handle === false) {
            throw new XxlJobException(sprintf('Failed to open lock file: %s.', $path));
        }

        try {
            $deadline = microtime(true) + $timeoutSeconds;
            while (! flock($handle, LOCK_EX | LOCK_NB)) {
                if (microtime(true) >= $deadline) {
                    throw new XxlJobException(sprintf('Timed out locking file: %s.', $path));
                }
                // 非阻塞锁配合协程睡眠，避免跨进程竞争阻塞 worker/dispatcher
                Coroutine::sleep(0.01);
            }
            return $handle;
        } catch (Throwable $throwable) {
            fclose($handle);
            throw $throwable;
        }
    }

    /**
     * @param resource $handle
     */
    public static function release($handle): void
    {
        flock($handle, LOCK_UN);
        fclose($handle);
    }

    public static function withLock(
        string $path,
        callable $callback,
        string $mode = 'c',
        float $timeoutSeconds = 15.0,
    ): mixed {
        $handle = self::acquire($path, $mode, $timeoutSeconds);
        try {
            return $callback($handle);
        } finally {
            self::release($handle);
        }
    }
}
