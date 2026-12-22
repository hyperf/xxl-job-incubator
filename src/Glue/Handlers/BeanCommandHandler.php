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

use Hyperf\XxlJob\Exception\XxlJobException;
use Hyperf\XxlJob\Executor\JobExecutorProcess;
use Hyperf\XxlJob\Handler\JobHandlerInvoker;
use Hyperf\XxlJob\Handler\JobHandlerManager;
use Hyperf\XxlJob\Requests\RunRequest;

/**
 * @internal
 */
class BeanCommandHandler implements GlueHandlerInterface
{
    public function __construct(
        protected JobHandlerManager $jobHandlerManager,
        protected JobExecutorProcess $jobExecutorProcess,
        protected JobHandlerInvoker $jobHandlerInvoker,
    ) {
    }

    public function handle(RunRequest $request)
    {
        $executorHandler = $request->getExecutorHandler();
        $jobDefinition = $this->jobHandlerManager->getJobHandlers($executorHandler);
        if (! $jobDefinition) {
            throw new XxlJobException(sprintf('Job handler [%s] not found', $executorHandler));
        }
        $this->jobExecutorProcess->execute($request, $this->jobHandlerInvoker->createCallable($jobDefinition));
    }
}
