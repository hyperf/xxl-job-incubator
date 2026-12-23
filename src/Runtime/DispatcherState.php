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

/**
 * @internal
 */
final class DispatcherState
{
    private bool $acceptingJobs = true;

    public function isAcceptingJobs(): bool
    {
        return $this->acceptingJobs;
    }

    public function accept(): void
    {
        $this->acceptingJobs = true;
    }

    public function stopAccepting(): void
    {
        $this->acceptingJobs = false;
    }
}
