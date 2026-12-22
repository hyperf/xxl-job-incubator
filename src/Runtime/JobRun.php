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

use Hyperf\XxlJob\Requests\RunRequest;
use Symfony\Component\Process\Process;

/**
 * @internal
 */
final class JobRun
{
    public ?int $coroutineId = null;

    public ?Process $process = null;

    private bool $killReported = false;

    public function __construct(public readonly RunRequest $request)
    {
    }

    public function markKillReported(): void
    {
        $this->killReported = true;
    }

    public function resetKillReported(): void
    {
        $this->killReported = false;
    }

    public function isKillReported(): bool
    {
        return $this->killReported;
    }
}
