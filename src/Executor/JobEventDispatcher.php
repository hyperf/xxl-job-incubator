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

use Psr\Container\ContainerInterface;
use Psr\EventDispatcher\EventDispatcherInterface;

/**
 * 延迟解析 EventDispatcher，避免监听器构造期经执行器反向触发事件分发器初始化。
 *
 * @internal
 */
class JobEventDispatcher implements EventDispatcherInterface
{
    protected ?EventDispatcherInterface $dispatcher = null;

    public function __construct(protected ContainerInterface $container)
    {
    }

    public function dispatch(object $event): object
    {
        return ($this->dispatcher ??= $this->container->get(EventDispatcherInterface::class))->dispatch($event);
    }
}
