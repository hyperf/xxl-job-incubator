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

namespace Hyperf\XxlJob\Api;

use Hyperf\XxlJob\Exception\XxlJobException;
use Hyperf\XxlJob\Infrastructure\Filesystem\AtomicFile;
use Hyperf\XxlJob\Infrastructure\Filesystem\FileLock;
use Hyperf\XxlJob\Runtime\RuntimePaths;
use Psr\Http\Message\ResponseInterface;

/**
 * @internal
 */
class JobCallbackGuard
{
    public function __construct(protected RuntimePaths $paths)
    {
    }

    public function execute(int $logId, callable $callback): ?ResponseInterface
    {
        return $this->executeMany([$logId], static function (array $pendingLogIds) use ($callback): ResponseInterface {
            return $callback();
        });
    }

    public function executeMany(array $logIds, callable $callback): ?ResponseInterface
    {
        $orderedIds = [];
        foreach ($logIds as $logId) {
            $logId = (int) $logId;
            if (! in_array($logId, $orderedIds, true)) {
                $orderedIds[] = $logId;
            }
        }
        $directory = $this->paths->logDir();
        if ($directory === '') {
            // 未配置文件日志目录时保留原有直发行为，避免把标记写到进程工作目录
            return $callback($orderedIds);
        }
        AtomicFile::ensureDir($directory);

        $lockIds = $orderedIds;
        sort($lockIds, SORT_NUMERIC);
        $handles = [];
        try {
            // 多回调按固定顺序加锁，避免不同批次以相反顺序持锁形成死锁
            foreach ($lockIds as $logId) {
                $handles[$logId] = $this->acquire($logId);
            }
            $pendingIds = [];
            foreach ($orderedIds as $logId) {
                if (! $this->isCompleted($handles[$logId])) {
                    $pendingIds[] = $logId;
                }
            }
            if ($pendingIds === []) {
                return null;
            }

            // 锁覆盖整个请求：其他进程只有等结果确定后，才能决定跳过或重试
            $response = $callback($pendingIds);
            foreach ($pendingIds as $logId) {
                $this->markCompleted($handles[$logId], $logId);
            }
            return $response;
        } finally {
            foreach ($handles as $handle) {
                FileLock::release($handle);
            }
        }
    }

    protected function acquire(int $logId)
    {
        return FileLock::acquire($this->paths->callbackMarker($logId), 'c+', 15.0);
    }

    protected function isCompleted($handle): bool
    {
        $status = stream_get_contents($handle);
        if ($status === false) {
            throw new XxlJobException('Failed to read XXL-JOB callback guard.');
        }
        return $status === 'done';
    }

    protected function markCompleted($handle, int $logId): void
    {
        // 只有 admin 请求成功才落完成标记；异常路径由 finally 解锁，后续调用仍可重试
        if (! ftruncate($handle, 0) || ! rewind($handle) || fwrite($handle, 'done') !== 4 || ! fflush($handle)) {
            throw new XxlJobException(sprintf('Failed to mark XXL-JOB callback completed for LogId:%s.', $logId));
        }
    }
}
