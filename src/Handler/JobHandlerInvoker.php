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

namespace Hyperf\XxlJob\Handler;

use Closure;
use Hyperf\XxlJob\Requests\RunRequest;
use Psr\Container\ContainerInterface;

/**
 * 统一执行 JobHandler 的 init → method → destroy 生命周期。
 *
 * @internal
 */
class JobHandlerInvoker
{
    public function __construct(protected ContainerInterface $container)
    {
    }

    public function createCallable(JobHandlerDefinition $definition): Closure
    {
        return function (RunRequest $request) use ($definition): void {
            $jobInstance = $this->container->get($definition->getClass());
            $init = $definition->getInit();
            $method = $definition->getMethod();
            $destroy = $definition->getDestroy();

            if (! empty($init) && method_exists($jobInstance, $init)) {
                $jobInstance->{$init}($request);
            }

            $jobInstance->{$method}($request);

            if (! empty($destroy) && method_exists($jobInstance, $destroy)) {
                $jobInstance->{$destroy}($request);
            }
        };
    }
}
