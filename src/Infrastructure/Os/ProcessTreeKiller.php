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

namespace Hyperf\XxlJob\Infrastructure\Os;

use Hyperf\XxlJob\Infrastructure\Engine\RuntimeEnvironment;
use Symfony\Component\Process\Process;

/**
 * @internal
 */
class ProcessTreeKiller
{
    public function __construct(
        protected ProcessInspector $processInspector,
        protected RuntimeEnvironment $runtimeEnvironment,
    ) {
    }

    /**
     * @return string[]
     */
    public function descendantPids(int $ppid): array
    {
        if ($ppid <= 0) {
            return [];
        }
        $descendants = [];
        $visited = [$ppid => true];
        $queue = [$ppid];
        while ($queue !== []) {
            $current = array_shift($queue);
            foreach ($this->processInspector->findDirectChildPids($current) as $childPid) {
                if (isset($visited[$childPid])) {
                    continue;
                }
                $visited[$childPid] = true;
                $descendants[] = (string) $childPid;
                $queue[] = $childPid;
            }
        }
        // 深层子进程优先终止，避免父进程死后孙进程变成孤儿
        return array_reverse($descendants);
    }

    public function killProcessTree(?Process $process, ?int $pid): bool
    {
        if ($this->runtimeEnvironment->isWindows()) {
            if (! $process instanceof Process) {
                return false;
            }
            $process->stop();
            return ! $process->isRunning();
        }
        if (! is_int($pid) || $pid <= 0) {
            return false;
        }
        $pids = $this->descendantPids($pid);
        $pids[] = (string) $pid;
        $killer = new Process(['kill', '-9', ...$pids]);
        $killer->run();
        return $killer->isSuccessful();
    }

    public function stopProcess(Process $process, float $timeout = 1.0): void
    {
        if ($process->isRunning()) {
            $process->stop($timeout);
        }
    }
}
