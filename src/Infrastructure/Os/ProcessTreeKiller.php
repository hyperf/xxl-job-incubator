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

use Hyperf\Coordinator\Coordinator;
use Hyperf\Coroutine\Coroutine;
use Hyperf\XxlJob\Infrastructure\Engine\RuntimeEnvironment;
use Symfony\Component\Process\Exception\ProcessSignaledException;
use Symfony\Component\Process\Exception\ProcessTimedOutException;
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
            foreach ($this->processInspector->findDirectChildPids((int)$current) as $childPid) {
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

        if (function_exists('posix_kill')) {
            $signal = defined('SIGKILL') ? SIGKILL : 9;
            $esrch = defined('POSIX_ESRCH') ? POSIX_ESRCH : 3;
            $allSignaled = true;
            foreach ($pids as $target) {
                $targetPid = (int) $target;
                if ($targetPid <= 0) {
                    continue;
                }
                if (@posix_kill($targetPid, $signal)) {
                    continue;
                }
                $errno = function_exists('posix_get_last_error') ? posix_get_last_error() : 0;
                // 子进程在扫描到发信号之间提前退出（ESRCH）属于正常竞态，不应判为终止失败
                if ($errno === $esrch || ! @posix_kill($targetPid, 0)) {
                    continue;
                }
                $allSignaled = false;
            }
            return $allSignaled || $this->isRootProcessGone($process, $pid);
        }

        $killer = new Process(['kill', '-9', ...$pids]);
        $killer->run();
        if ($killer->isSuccessful()) {
            return true;
        }
        // GNU kill 在任一子进程已退出时会返回 1，改以目标根进程是否仍存活为准
        return $this->isRootProcessGone($process, $pid);
    }

    /**
     * 等待进程结束；超时先按进程树终止，避免 Symfony 原生超时只杀父进程导致孙进程被 init 接管。
     */
    public function waitProcess(Process $process, ?float $timeout = null, ?callable $callback = null): void
    {
        if ($timeout === null || $timeout <= 0) {
            $process->wait($callback);
            return;
        }

        $coordinator = new Coordinator();
        $timedOut = false;
        $cid = Coroutine::create(function () use ($process, $timeout, $coordinator, &$timedOut): void {
            if ($coordinator->yield($timeout)) {
                return;
            }
            $timedOut = true;
            $this->killProcessTree($process, $process->getPid());
        });
        if ($cid < 0) {
            // 超时监控协程创建失败时降级使用 Symfony 原生超时，避免超时控制静默失效
            $process->setTimeout($timeout);
        }

        try {
            $process->wait($callback);
            if ($timedOut) {
                throw new ProcessTimedOutException($process, ProcessTimedOutException::TYPE_GENERAL);
            }
        } catch (ProcessSignaledException $exception) {
            if ($timedOut) {
                throw new ProcessTimedOutException($process, ProcessTimedOutException::TYPE_GENERAL);
            }
            throw $exception;
        } finally {
            $coordinator->resume();
        }
    }

    public function stopProcess(Process $process, float $timeout = 1.0): void
    {
        if (! $process->isRunning()) {
            return;
        }
        if ($this->runtimeEnvironment->isWindows()) {
            $process->stop($timeout);
            return;
        }
        $pid = $process->getPid();
        // 失败/超时回收也要按进程树终止，避免只杀父进程后后台孙进程被 init 接管继续运行
        if (is_int($pid) && $pid > 0 && $this->killProcessTree($process, $pid)) {
            try {
                // 回收子进程并刷新 Symfony 进程状态，避免 kill 返回后 isRunning() 仍短暂为 true
                $process->wait();
            } catch (ProcessSignaledException) {
                // SIGKILL 终止后 wait 抛出信号异常属于预期结果
            }
            return;
        }
        if ($process->isRunning()) {
            $process->stop($timeout);
        }
    }

    protected function isRootProcessGone(?Process $process, int $pid): bool
    {
        if ($process instanceof Process && ! $process->isRunning()) {
            return true;
        }
        if ($this->processInspector->readStartTime($pid) !== null) {
            return false;
        }
        if (function_exists('posix_kill')) {
            return ! @posix_kill($pid, 0);
        }
        return false;
    }
}
