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

use Hyperf\Coordinator\Coordinator;
use Hyperf\XxlJob\Requests\RunRequest;

/**
 * @internal
 */
class RunningJobRegistry
{
    /**
     * @var array<int, JobRun>
     */
    protected array $runs = [];

    /**
     * @var array<int, Coordinator>
     */
    protected array $coordinators = [];

    public function put(RunRequest $request): JobRun
    {
        $jobRun = new JobRun($request);
        $this->runs[$request->getJobId()] = $jobRun;
        return $jobRun;
    }

    public function get(int $jobId): ?JobRun
    {
        return $this->runs[$jobId] ?? null;
    }

    public function has(int $jobId): bool
    {
        return isset($this->runs[$jobId]);
    }

    /**
     * @return int[]
     */
    public function runningJobIds(): array
    {
        return array_keys($this->runs);
    }

    public function remove(int $jobId, int $logId = 0): void
    {
        $coordinator = $this->getCoordinator($logId);
        unset($this->coordinators[$logId]);
        // 旧运行收尾只清理同 logId 的登记，避免删掉同 jobId 已开始的新一代运行
        if (isset($this->runs[$jobId]) && $this->runs[$jobId]->request->getLogId() === $logId) {
            unset($this->runs[$jobId]);
        }
        // 即使登记已换代，也要唤醒仍在等待当前 logId 的协程
        $coordinator->resume();
    }

    public function wait(int $logId, int $timeout = -1): bool
    {
        if (! isset($this->coordinators[$logId]) && ! $this->hasRunningLogId($logId)) {
            // 任务可能在调用 wait 前已完成并删除 Coordinator，此时应直接返回完成而不是新建后空等
            return true;
        }
        return $this->getCoordinator($logId)->yield($timeout);
    }

    private function hasRunningLogId(int $logId): bool
    {
        foreach ($this->runs as $jobRun) {
            if ($jobRun->request->getLogId() === $logId) {
                return true;
            }
        }
        return false;
    }

    private function getCoordinator(int $logId): Coordinator
    {
        if (! isset($this->coordinators[$logId])) {
            $this->coordinators[$logId] = new Coordinator();
        }
        return $this->coordinators[$logId];
    }
}
