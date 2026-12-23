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

namespace Hyperf\XxlJob\Glue\Handlers;

use Hyperf\XxlJob\Annotation\XxlJob;
use Hyperf\XxlJob\Executor\ExecutorResolver;
use Hyperf\XxlJob\Handler\JobHandlerInvoker;
use Hyperf\XxlJob\Handler\JobHandlerManager;
use Hyperf\XxlJob\Requests\RunRequest;

/**
 * @internal
 */
class BeanHandler implements GlueHandlerInterface
{
    public function __construct(
        protected JobHandlerManager $jobHandlerManager,
        protected ExecutorResolver $executorResolver,
        protected JobHandlerInvoker $jobHandlerInvoker,
    ) {
    }

    public function handle(RunRequest $request)
    {
        $executorHandler = $request->getExecutorHandler();
        $jobDefinition = $this->jobHandlerManager->getJobHandlers($executorHandler);
        $executionMode = $jobDefinition->getExecutionMode();
        if ($executionMode !== XxlJob::COROUTINE && $executionMode !== XxlJob::PROCESS) {
            return;
        }
        $executor = $this->executorResolver->resolveForMode($executionMode);
        $callback = $executionMode === XxlJob::COROUTINE
            ? $this->jobHandlerInvoker->createCallable($jobDefinition)
            : null;
        $executor->run($request, $callback);
    }
}
