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

namespace Hyperf\XxlJob\Executor;

use Hyperf\XxlJob\Annotation\XxlJob;
use Hyperf\XxlJob\Config;
use Hyperf\XxlJob\Glue\GlueEnum;
use Hyperf\XxlJob\Infrastructure\Engine\RuntimeEnvironment;
use Hyperf\XxlJob\Runtime\JobRunInfoStore;
use Hyperf\XxlJob\Runtime\RunningJobRegistry;

/**
 * 唯一的执行器选择入口。
 *
 * @internal
 */
class ExecutorResolver
{
    public function __construct(
        protected Config $config,
        protected RuntimeEnvironment $runtimeEnvironment,
        protected RunningJobRegistry $runningJobRegistry,
        protected JobRunInfoStore $runInfoStore,
        protected JobExecutorCoroutine $coroutineExecutor,
        protected JobExecutorProcess $processExecutor,
        protected ScriptExecutor $scriptExecutor,
    ) {
    }

    public function resolveExecutionMode(XxlJob $annotation): string
    {
        $executionMode = $annotation->executionMode ?: $this->config->getExecutionMode();
        if ($executionMode === XxlJob::PROCESS) {
            return XxlJob::PROCESS;
        }
        if ($executionMode === XxlJob::COROUTINE) {
            return XxlJob::COROUTINE;
        }
        return $this->runtimeEnvironment->defaultExecutionMode();
    }

    public function resolveForMode(string $executionMode): JobExecutorInterface
    {
        return $executionMode === XxlJob::PROCESS
            ? $this->processExecutor
            : $this->coroutineExecutor;
    }

    public function resolveForJob(int $jobId): ?JobExecutorInterface
    {
        $info = $this->runInfoStore->get($jobId);
        if ($info !== []) {
            return match ($info['executorType']) {
                JobRunInfoStore::TYPE_SCRIPT => $this->scriptExecutor,
                JobRunInfoStore::TYPE_PROCESS => $this->processExecutor,
                default => $this->coroutineExecutor,
            };
        }

        $jobRun = $this->runningJobRegistry->get($jobId);
        if ($jobRun === null) {
            return null;
        }
        if (GlueEnum::isExists($jobRun->request->getGlueType()) && GlueEnum::isScript($jobRun->request->getGlueType())) {
            return $this->scriptExecutor;
        }
        return $jobRun->process !== null
            ? $this->processExecutor
            : $this->coroutineExecutor;
    }
}
