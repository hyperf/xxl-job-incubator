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

namespace Hyperf\XxlJob\Delivery;

use Hyperf\XxlJob\Exception\XxlJobException;
use Hyperf\XxlJob\Infrastructure\Filesystem\AtomicFile;
use Hyperf\XxlJob\Runtime\RuntimePaths;
use Throwable;

/**
 * @internal
 */
class JobPipeFileStore
{
    public function __construct(protected RuntimePaths $paths)
    {
    }

    public function putPayload(string $payload): string
    {
        $directory = $this->prepareDirectory();
        $path = tempnam($directory, 'payload_');
        if ($path === false) {
            throw new XxlJobException('Failed to create XXL-JOB pipe payload file.');
        }
        try {
            if (file_put_contents($path, $payload) !== strlen($payload)) {
                throw new XxlJobException('Failed to write XXL-JOB pipe payload file.');
            }
            return $path;
        } catch (Throwable $throwable) {
            if (is_file($path)) {
                @unlink($path);
            }
            throw $throwable;
        }
    }

    public function publishReply(string $replyId, int $code, string $message = ''): void
    {
        $this->assertReplyId($replyId);
        $json = json_encode(['code' => $code, 'msg' => $message], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($json === false) {
            throw new XxlJobException('Failed to encode XXL-JOB kill reply.');
        }
        // 先完整写临时文件再 rename，等待方永远不会读到半截 ACK
        AtomicFile::write($this->paths->pipeReplyFile($replyId), $json, 'reply_tmp_');
    }

    public function consumeReply(string $replyId): ?array
    {
        $this->assertReplyId($replyId);
        $path = $this->paths->pipeReplyFile($replyId);
        if (! is_file($path)) {
            return null;
        }
        $contents = @file_get_contents($path);
        if ($contents === false) {
            return is_file($path) ? throw new XxlJobException('Failed to read XXL-JOB kill reply.') : null;
        }
        @unlink($path);
        $reply = json_decode($contents, true);
        if (! is_array($reply) || ! is_int($reply['code'] ?? null)) {
            throw new XxlJobException('Invalid XXL-JOB kill reply.');
        }
        return $reply;
    }

    public function cleanup(int $maxAgeSeconds = 300): void
    {
        $directory = $this->paths->pipeDir();
        $deadline = time() - $maxAgeSeconds;

        if (is_dir($directory)) {
            $this->cleanupDirectoryFiles($directory, $deadline);
        }

        // $maxAgeSeconds < 0 通常用于单测强制清理当前实例目录，避免跨目录波及同机其他并发实例
        if ($maxAgeSeconds < 0) {
            return;
        }

        $realCurrentDir = is_dir($directory) ? (realpath($directory) ?: $directory) : $directory;
        foreach (glob(sys_get_temp_dir() . '/xxl_job_pipe_*') ?: [] as $path) {
            if (is_file($path)) {
                $mtime = @filemtime($path);
                if ($mtime !== false && $mtime < $deadline) {
                    @unlink($path);
                }
                continue;
            }
            if (! is_dir($path)) {
                continue;
            }
            $realPath = realpath($path) ?: $path;
            if ($realPath === $realCurrentDir) {
                continue;
            }
            // 删除子文件会刷新父目录 mtime，必须在清理前采样目录 mtime
            $dirMtime = @filemtime($path);
            $this->cleanupDirectoryFiles($path, $deadline);
            if ($dirMtime !== false && $dirMtime < $deadline && $this->isDirectoryEmpty($path)) {
                @rmdir($path);
            }
        }
    }

    public function getDirectory(): string
    {
        return $this->paths->pipeDir();
    }

    protected function prepareDirectory(): string
    {
        $directory = $this->paths->pipeDir();
        AtomicFile::ensureDir($directory);
        return $directory;
    }

    protected function assertReplyId(string $replyId): void
    {
        if (! preg_match('/^[a-f0-9]{32}$/', $replyId)) {
            throw new XxlJobException('Invalid XXL-JOB kill reply id.');
        }
    }

    protected function cleanupDirectoryFiles(string $directory, int $deadline): void
    {
        foreach (array_merge(
            glob($directory . '/payload_*') ?: [],
            glob($directory . '/reply_*') ?: [],
        ) as $path) {
            // 只清理超过宽限期的文件，避免 dispatcher 重启时误删正在投递的新消息
            if (is_file($path)) {
                $mtime = @filemtime($path);
                if ($mtime !== false && $mtime < $deadline) {
                    @unlink($path);
                }
            }
        }
    }

    protected function isDirectoryEmpty(string $directory): bool
    {
        $entries = @scandir($directory);
        if (! is_array($entries)) {
            return false;
        }
        return count(array_diff($entries, ['.', '..'])) === 0;
    }
}
