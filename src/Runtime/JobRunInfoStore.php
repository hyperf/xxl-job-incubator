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

namespace Hyperf\XxlJob\Runtime;

use Hyperf\XxlJob\Exception\XxlJobException;
use Hyperf\XxlJob\Infrastructure\Filesystem\AtomicFile;
use Hyperf\XxlJob\Infrastructure\Filesystem\FileLock;
use Hyperf\XxlJob\Infrastructure\Os\ProcessInspector;
use Hyperf\XxlJob\Requests\RunRequest;

/**
 * @internal
 */
class JobRunInfoStore
{
    public const TYPE_COROUTINE = 'coroutine';

    public const TYPE_PROCESS = 'process';

    public const TYPE_SCRIPT = 'script';

    private const ALLOWED_TYPES = [
        self::TYPE_COROUTINE,
        self::TYPE_PROCESS,
        self::TYPE_SCRIPT,
    ];

    public function __construct(
        protected RuntimePaths $paths,
        protected ProcessInspector $processInspector,
    ) {
    }

    /**
     * 发布一代运行信息；同 jobId 的新 logId 会整体替换旧记录。
     */
    public function put(RunRequest $request, string $executorType, ?int $pid = null): string
    {
        if (! in_array($executorType, self::ALLOWED_TYPES, true)) {
            throw new XxlJobException(sprintf('Invalid XXL-JOB executor type: %s.', $executorType));
        }

        $jobId = $request->getJobId();
        $ownerPid = getmypid();
        $data = [
            'jobId' => $jobId,
            'logId' => $request->getLogId(),
            'executorType' => $executorType,
            'ownerPid' => $ownerPid === false ? null : $ownerPid,
            'ownerStartTime' => $this->processInspector->readStartTime($ownerPid === false ? null : $ownerPid),
            'pid' => $pid,
            'pidStartTime' => $this->processInspector->readStartTime($pid),
            'createTime' => time(),
            'runRequest' => $request->jsonSerialize(),
        ];

        $this->withLock($jobId, function () use ($jobId, $data): void {
            $this->writeUnlocked($jobId, $data);
        });
        return $this->getFilePath($jobId);
    }

    /**
     * 子进程启动后只补 PID，且必须仍属于同一 logId，防止旧任务覆盖新一代记录。
     */
    public function updatePid(RunRequest $request, int $pid): bool
    {
        $jobId = $request->getJobId();
        $logId = $request->getLogId();
        return $this->withLock($jobId, function () use ($jobId, $logId, $pid): bool {
            $info = $this->get($jobId);
            if (($info['logId'] ?? null) !== $logId) {
                return false;
            }
            $info['pid'] = $pid;
            $info['pidStartTime'] = $this->processInspector->readStartTime($pid);
            unset($info['filePath']);
            $this->writeUnlocked($jobId, $info);
            return true;
        });
    }

    public function get(int $jobId): array
    {
        $path = $this->getFilePath($jobId);
        if (! is_file($path)) {
            return [];
        }
        $contents = @file_get_contents($path);
        if ($contents === false) {
            // rename/unlink 的并发窗口中文件可能刚好消失，按无运行记录处理
            return is_file($path) ? $this->invalidInfo($path) : [];
        }
        $info = json_decode($contents, true);
        $required = ['jobId', 'logId', 'executorType', 'ownerPid', 'ownerStartTime', 'pid', 'pidStartTime', 'createTime', 'runRequest'];
        if (! is_array($info)
            || array_diff($required, array_keys($info)) !== []
            || $info['jobId'] !== $jobId
            || ! in_array($info['executorType'], self::ALLOWED_TYPES, true)
            || ! is_array($info['runRequest'])) {
            return $this->invalidInfo($path);
        }

        $info['runRequest'] = RunRequest::create($info['runRequest']);
        $info['filePath'] = $path;
        return $info;
    }

    public function remove(int $jobId, int $logId): void
    {
        $this->withLock($jobId, function () use ($jobId, $logId): void {
            $info = $this->get($jobId);
            if (($info['logId'] ?? null) !== $logId) {
                return;
            }
            $path = $this->getFilePath($jobId);
            if (is_file($path) && ! @unlink($path)) {
                throw new XxlJobException(sprintf('Failed to remove XXL-JOB run info file: %s.', $path));
            }
        });
    }

    public function isRun(array $info): bool
    {
        if ($info === []) {
            return false;
        }
        if ($info['executorType'] === self::TYPE_COROUTINE) {
            return $this->isPidAlive($info['ownerPid'], $info['ownerStartTime']);
        }

        // 进程/脚本任务会先发布请求、再启动子进程；启动窗口内以属主存活判断
        if ($info['pid'] === null) {
            return $this->isPidAlive($info['ownerPid'], $info['ownerStartTime']);
        }
        return $this->isPidAlive($info['pid'], $info['pidStartTime']);
    }

    public function hasLiveProcess(array $info): bool
    {
        $pid = $info['pid'] ?? null;
        if (! is_int($pid) || $pid <= 0) {
            return false;
        }
        if ($this->processInspector->readStartTime($pid) !== null) {
            return true;
        }
        return function_exists('posix_kill') && @posix_kill($pid, 0);
    }

    public function getFilePath(int $jobId): string
    {
        return $this->paths->runInfoFile($jobId);
    }

    protected function writeUnlocked(int $jobId, array $info): void
    {
        $json = json_encode($info, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if ($json === false) {
            throw new XxlJobException('Failed to encode XXL-JOB run info.');
        }

        AtomicFile::write($this->getFilePath($jobId), $json, '.xxl_job_info_');
    }

    protected function withLock(int $jobId, callable $callback): mixed
    {
        // 替换、核对 logId 后删除必须共用一把锁，否则存在 TOCTOU 窗口
        return FileLock::withLock(
            $this->paths->runInfoLock($jobId),
            static fn () => $callback(),
            'c',
            15.0,
        );
    }

    protected function isPidAlive(?int $pid, ?int $expectedStartTime): bool
    {
        if ($pid === null || $pid <= 0) {
            return false;
        }
        $actualStartTime = $this->processInspector->readStartTime($pid);
        if ($expectedStartTime !== null || $actualStartTime !== null) {
            // 同时校验 PID 与启动标识，防止退出后 PID 被复用而误判、误杀
            return $expectedStartTime !== null && $actualStartTime === $expectedStartTime;
        }
        if (function_exists('posix_kill')) {
            return @posix_kill($pid, 0);
        }
        return false;
    }

    protected function invalidInfo(string $path): array
    {
        throw new XxlJobException(sprintf('Invalid XXL-JOB run info file: %s.', $path));
    }
}
