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

namespace Hyperf\XxlJob\Service\Executor;

use Hyperf\Coroutine\Coroutine;
use Hyperf\XxlJob\Command\JobCommand;
use Hyperf\XxlJob\Context\JobContext;
use Hyperf\XxlJob\Exception\XxlJobException;
use Hyperf\XxlJob\Requests\RunRequest;
use Symfony\Component\Process\Exception\ProcessSignaledException;
use Symfony\Component\Process\Exception\ProcessTimedOutException;
use Symfony\Component\Process\Process;
use Throwable;

use const DIRECTORY_SEPARATOR;

class JobExecutorProcess extends AbstractJobExecutor
{
    protected static array $content = [];

    public function isRun(int $jobId): bool
    {
        $runProcess = JobRunContent::getId($jobId)?->getExtension('process');
        if ($runProcess instanceof Process && $runProcess->isRunning()) {
            return true;
        }

        $info = $this->getJobFileInfo($jobId);
        if ($info === [] || $info['executorType'] !== JobRunInfoStore::TYPE_PROCESS) {
            return false;
        }
        if ($this->jobRunInfoStore()->isRun($info)) {
            return true;
        }
        $this->jobRunInfoStore()->remove($jobId, $info['logId']);
        return false;
    }

    public function kill(int $jobId, int $logId = 0, string $msg = ''): bool
    {
        $runRequest = JobRunContent::getId($jobId);
        $info = $this->getJobFileInfo($jobId);
        if (! $runRequest) {
            if ($info === []) {
                return true;
            }
            $runRequest = $info['runRequest'];
        }
        $currentLogId = $runRequest->getLogId();
        if ($logId > 0 && $logId !== $currentLogId) {
            // 终止旧 logId 时不能误伤同 jobId 已启动的新任务
            return true;
        }
        if ($info !== [] && $info['logId'] !== $currentLogId && ! $runRequest->getExtension('process') instanceof Process) {
            // 本地只剩旧请求且没有进程对象时，共享文件里的新 logId 不能作为旧任务的终止目标
            return true;
        }
        $logId = $currentLogId;

        $runProcess = $runRequest->getExtension('process');
        $pid = $runProcess instanceof Process ? $runProcess->getPid() : ($info['pid'] ?? null);
        if (! $runProcess instanceof Process) {
            if ($info === [] || $info['executorType'] !== JobRunInfoStore::TYPE_PROCESS) {
                return false;
            }
            if (! $this->jobRunInfoStore()->isRun($info)) {
                if ($this->jobRunInfoStore()->hasLiveProcess($info)) {
                    $this->stdoutLogger->error(sprintf('XXL-JOB JobId:%s LogId:%s process identity mismatch; refusing to kill a reused pid.', $jobId, $logId));
                    return false;
                }
                $this->jobRunInfoStore()->remove($jobId, $logId);
                return true;
            }
            // 远程只有 PID 数字，没有本地 Process 对象证明身份，缺失启动标识时宁可拒绝也不能误杀
            if (($info['pidStartTime'] ?? null) === null) {
                $this->stdoutLogger->error(sprintf('XXL-JOB JobId:%s LogId:%s cannot verify the process identity.', $jobId, $logId));
                return false;
            }
        }

        if ($msg !== '') {
            // 标记由 kill 统一上报终止原因，避免 executeCommand 的 finally 竞态覆盖文案
            $runRequest->setExtension('killCallback', true);
        }

        try {
            if ('\\' === DIRECTORY_SEPARATOR) {
                if (! $runProcess instanceof Process) {
                    $runRequest->setExtension('killCallback', false);
                    return false;
                }
                $runProcess->stop();
                $terminated = ! $runProcess->isRunning();
            } elseif (is_int($pid) && $pid > 0) {
                $realPids = $this->getPidByPpid($pid);
                $realPids[] = (string) $pid;
                $process = new Process(['kill', '-9', ...$realPids]);
                $process->run();
                $terminated = $process->isSuccessful();
            } else {
                $terminated = false;
            }

            if (! $terminated) {
                $stillRunning = $runProcess instanceof Process
                    ? $runProcess->isRunning()
                    : $this->jobRunInfoStore()->isRun($info);
                if ($stillRunning) {
                    $runRequest->setExtension('killCallback', false);
                    $this->stdoutLogger->error(sprintf('XXL-JOB JobId:%s LogId:%s could not be killed.', $jobId, $logId));
                    return false;
                }
            }
        } catch (Throwable $throwable) {
            $runRequest->setExtension('killCallback', false);
            $this->stdoutLogger->error($throwable->getMessage());
            return false;
        }

        $this->jobRunInfoStore()->remove($jobId, $logId);
        if ($msg) {
            JobContext::setJobLogId($logId);
            $this->jobExecutorLogger->warning($msg);
            $this->callbackSafely($runRequest, 500, $msg);
        }
        return true;
    }

    public function getPidByPpid(int $ppid): array
    {
        if ($ppid <= 0) {
            return [];
        }
        $descendants = [];
        $visited = [$ppid => true];
        $queue = [$ppid];
        while ($queue !== []) {
            $current = array_shift($queue);
            foreach ($this->findDirectChildPids($current) as $childPid) {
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

    /**
     * @return int[]
     */
    protected function findDirectChildPids(int $ppid): array
    {
        // Linux 优先直接扫描 /proc，避免精简 Alpine 容器缺少 pgrep 时静默漏杀子进程
        if (is_dir('/proc') && is_readable('/proc')) {
            $children = [];
            foreach (glob('/proc/[0-9]*/stat') ?: [] as $statFile) {
                $stat = @file_get_contents($statFile);
                if ($stat === false) {
                    continue;
                }
                $closing = strrpos($stat, ')');
                if ($closing === false) {
                    continue;
                }
                $fields = explode(' ', trim(substr($stat, $closing + 2)));
                // /proc/[pid]/stat 右括号后依次为 state(0), ppid(1)
                if (isset($fields[1]) && is_numeric($fields[1]) && (int) $fields[1] === $ppid) {
                    $pid = (int) basename(dirname($statFile));
                    if ($pid > 0) {
                        $children[] = $pid;
                    }
                }
            }
            return $children;
        }

        $pids = shell_exec(sprintf('pgrep -P %d 2>/dev/null', $ppid));
        $pids = trim((string) $pids);
        if ($pids === '') {
            return [];
        }
        $children = [];
        foreach (preg_split('/\s+/', $pids) ?: [] as $pid) {
            if (ctype_digit($pid) && (int) $pid > 0) {
                $children[] = (int) $pid;
            }
        }
        return $children;
    }

    public function run(RunRequest $request, ?callable $callback): void
    {
        $this->executeCommand($request);
    }

    public function prepareJobFileInfo(RunRequest $request): string
    {
        // 先发布请求再启动子进程，快速结束的子进程也不会读到旧 logId 或半截文件
        return $this->jobRunInfoStore()->put($request, JobRunInfoStore::TYPE_PROCESS);
    }

    public function putJobFileInfo(?int $pid, RunRequest $request): string
    {
        if ($pid === null || $pid <= 0) {
            throw new XxlJobException(sprintf('XXL-JOB JobId:%s LogId:%s process pid is unavailable.', $request->getJobId(), $request->getLogId()));
        }
        return $this->jobRunInfoStore()->put($request, JobRunInfoStore::TYPE_PROCESS, $pid);
    }

    public function updateJobFilePid(RunRequest $request, int $pid): bool
    {
        return $this->jobRunInfoStore()->updatePid($request, $pid);
    }

    public function getJobFileInfo(int $jobId): array
    {
        return $this->jobRunInfoStore()->get($jobId);
    }

    public function removeJobFileInfo(int $jobId, int $logId): void
    {
        $this->jobRunInfoStore()->remove($jobId, $logId);
    }

    public function executeCommand(RunRequest $request): void
    {
        $command = $this->config->getStartCommand();
        $command[] = JobCommand::COMMAND_NAME;
        $command[] = '-j';
        $command[] = $request->getJobId();
        $command[] = '-l';
        $command[] = $request->getLogId();
        $this->stdoutLogger->debug('XXL-JOB execute commands:' . implode(' ', $command));
        Coroutine::create(function () use ($command, $request) {
            $process = null;
            $failure = null;
            try {
                JobContext::setJobLogId($request->getLogId());
                $this->prepareJobFileInfo($request);
                $executorTimeout = $request->getExecutorTimeout();
                $process = new Process($command, timeout: $executorTimeout > 0 ? $executorTimeout : null);
                $process->start();
                $request->setExtension('process', $process);
                $pid = $process->getPid();
                // 进程可能快速退出，此时 getPid() 可以为 null；交给 wait() 获取真实退出状态而不是触发 TypeError
                if ($pid !== null && ! $this->updateJobFilePid($request, $pid)) {
                    throw new XxlJobException('The job has been superseded by a new logId before its pid was published.');
                }
                $process->wait();
                if (! $process->isSuccessful()) {
                    $errorOutput = trim($process->getErrorOutput());
                    $failure = sprintf(
                        'XXL-JOB: JobId:%s LogId:%s %s',
                        $request->getJobId(),
                        $request->getLogId(),
                        $errorOutput !== '' ? $errorOutput : sprintf('Process exited with code %s.', $process->getExitCode() ?? 'unknown')
                    );
                }
            } catch (ProcessSignaledException $exception) {
                $failure = sprintf('XXL-JOB: JobId:%s LogId:%s %s', $request->getJobId(), $request->getLogId(), $exception->getMessage());
            } catch (ProcessTimedOutException) {
                $failure = 'scheduling center kill job. [job running, killed]';
                $this->jobExecutorLogger->warning($failure);
            } catch (Throwable $throwable) {
                $failure = sprintf('XXL-JOB: JobId:%s LogId:%s %s', $request->getJobId(), $request->getLogId(), $throwable->getMessage());
            } finally {
                if ($failure !== null) {
                    if ($process instanceof Process) {
                        $this->stopProcess($process);
                    }
                    $this->stdoutLogger->warning($failure);
                    // 父进程只补失败结果；成功任务的业务回调由子进程负责，kill 路径则由 kill() 统一上报
                    if (! $request->getExtension('killCallback')) {
                        $this->callbackSafely($request, 500, $failure);
                    }
                }
                try {
                    $this->removeJobFileInfo($request->getJobId(), $request->getLogId());
                } catch (Throwable $throwable) {
                    $this->stdoutLogger->error($throwable->getMessage());
                } finally {
                    JobRunContent::remove($request->getJobId(), $request->getLogId());
                }
            }
        });
    }

    protected function stopProcess(Process $process): void
    {
        try {
            if ($process->isRunning()) {
                $process->stop(1);
            }
        } catch (Throwable $throwable) {
            // 回收失败仍需继续回调和清理本 logId，不能让异常逃出 finally
            $this->stdoutLogger->error($throwable->getMessage());
        }
    }
}
