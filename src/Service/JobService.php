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

use Hyperf\XxlJob\Config;
use Hyperf\XxlJob\Delivery\DispatcherClient;
use Hyperf\XxlJob\Delivery\JobPipeMessage;
use Hyperf\XxlJob\Exception\GlueHandlerExecutionException;
use Hyperf\XxlJob\Glue\GlueEnum;
use Hyperf\XxlJob\Glue\GlueHandlerManager;
use Hyperf\XxlJob\Handler\JobHandlerManager;
use Hyperf\XxlJob\Infrastructure\Engine\RuntimeEnvironment;
use Hyperf\XxlJob\Requests\RunRequest;

/**
 * @internal
 */
class JobService
{
    public function __construct(
        protected GlueHandlerManager $glueHandlerManager,
        protected JobHandlerManager $jobHandlerManager,
        protected Config $config,
        protected RuntimeEnvironment $runtimeEnvironment,
        protected DispatcherClient $dispatcherClient,
        protected JobSerialExecutionService $jobSerialExecutionService,
        protected JobKiller $jobKiller,
    ) {
    }

    public function send(?RunRequest $runRequest = null, int $killJobId = 0): void
    {
        if ($this->runtimeEnvironment->hasDispatcherProcess()) {
            $replyId = $killJobId > 0 ? bin2hex(random_bytes(16)) : null;
            $message = new JobPipeMessage(
                runRequest: $runRequest,
                killJobId: $killJobId,
                fromWorkerId: $this->runtimeEnvironment->currentWorkerId(),
                replyId: $replyId,
            );
            $this->dispatcherClient->send($message);
            return;
        }
        $this->jobSerialExecutionService->handle($runRequest, $killJobId);
    }

    public function executorBlockStrategy(RunRequest $runRequest): void
    {
        $glueType = $runRequest->getGlueType();
        // 不支持的 glueType 在这里就拒绝：否则 /trigger 已回 200，dispatcher 里才抛异常且 admin 收不到回调
        if (! $this->glueHandlerManager->supports($glueType)) {
            throw new GlueHandlerExecutionException(sprintf('The glue type %s is invalid or does not support yet.', $glueType));
        }

        // 3.5.0 新增执行器级 GLUE 开关；与官方一致，BEAN 始终允许，非 BEAN 统一拒绝
        if ($glueType !== GlueEnum::BEAN && ! $this->config->isGlueEnabled()) {
            throw new GlueHandlerExecutionException(sprintf(
                'The glue type %s is disabled, please set xxl_job.glue_enabled=true to enable it.',
                $glueType
            ));
        }

        if ($glueType === GlueEnum::BEAN) {
            $executorHandler = $runRequest->getExecutorHandler();
            $jobDefinition = $this->jobHandlerManager->getJobHandlers($executorHandler);
            if (empty($jobDefinition) || ! method_exists($jobDefinition->getClass(), $jobDefinition->getMethod())) {
                throw new GlueHandlerExecutionException(sprintf('The definition of executor handler %s is invalid.', $executorHandler));
            }
        }
        $this->send($runRequest);
    }

    public function kill(int $jobId, int $logId = 0, string $msg = ''): bool
    {
        return $this->jobKiller->kill($jobId, $logId, $msg);
    }

    public function isRun(int $jobId): bool
    {
        return $this->jobKiller->isRun($jobId);
    }
}
