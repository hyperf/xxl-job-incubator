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

namespace Hyperf\XxlJob\Service;

use Hyperf\XxlJob\Executor\ExecutorResolver;
use Hyperf\XxlJob\Runtime\JobRunInfoStore;
use Hyperf\XxlJob\Runtime\RunningJobRegistry;

/**
 * 统一的任务状态探测与终止入口。
 *
 * @internal
 */
class JobKiller
{
    public function __construct(
        protected ExecutorResolver $executorResolver,
        protected RunningJobRegistry $runningJobRegistry,
        protected JobRunInfoStore $runInfoStore,
    ) {
    }

    public function kill(int $jobId, int $logId = 0, string $msg = ''): bool
    {
        if (! $this->runningJobRegistry->has($jobId) && $this->runInfoStore->get($jobId) === []) {
            return true;
        }
        $executor = $this->executorResolver->resolveForJob($jobId);
        if ($executor === null) {
            return true;
        }
        return $executor->kill($jobId, $logId, $msg);
    }

    public function isRun(int $jobId): bool
    {
        if (! $this->runningJobRegistry->has($jobId) && $this->runInfoStore->get($jobId) === []) {
            return false;
        }
        $executor = $this->executorResolver->resolveForJob($jobId);
        if ($executor === null) {
            return false;
        }
        return $executor->isRun($jobId);
    }
}
