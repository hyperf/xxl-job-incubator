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
use Psr\Container\ContainerInterface;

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
        protected ContainerInterface $container,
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
            ? $this->processExecutor()
            : $this->coroutineExecutor();
    }

    public function resolveForJob(int $jobId): ?JobExecutorInterface
    {
        $info = $this->runInfoStore->get($jobId);
        if ($info !== []) {
            return match ($info['executorType']) {
                JobRunInfoStore::TYPE_SCRIPT => $this->scriptExecutor(),
                JobRunInfoStore::TYPE_PROCESS => $this->processExecutor(),
                default => $this->coroutineExecutor(),
            };
        }

        $jobRun = $this->runningJobRegistry->get($jobId);
        if ($jobRun === null) {
            return null;
        }
        if (GlueEnum::isExists($jobRun->request->getGlueType()) && GlueEnum::isScript($jobRun->request->getGlueType())) {
            return $this->scriptExecutor();
        }
        return $jobRun->process !== null
            ? $this->processExecutor()
            : $this->coroutineExecutor();
    }

    // 执行器依赖 EventDispatcher，而监听器又依赖本解析器；构造期直接注入执行器会在
    // EventDispatcher 初始化时形成循环依赖，因此按需从容器解析
    protected function coroutineExecutor(): JobExecutorCoroutine
    {
        return $this->container->get(JobExecutorCoroutine::class);
    }

    protected function processExecutor(): JobExecutorProcess
    {
        return $this->container->get(JobExecutorProcess::class);
    }

    protected function scriptExecutor(): ScriptExecutor
    {
        return $this->container->get(ScriptExecutor::class);
    }
}
