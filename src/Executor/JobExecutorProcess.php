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

use Hyperf\Contract\StdoutLoggerInterface;
use Hyperf\Coroutine\Coroutine;
use Hyperf\XxlJob\Api\CallbackMessage;
use Hyperf\XxlJob\Api\CallbackReporter;
use Hyperf\XxlJob\Command\JobCommand;
use Hyperf\XxlJob\Config;
use Hyperf\XxlJob\Context\JobContext;
use Hyperf\XxlJob\Exception\XxlJobException;
use Hyperf\XxlJob\Infrastructure\Os\ProcessTreeKiller;
use Hyperf\XxlJob\Logger\JobExecutorLoggerInterface;
use Hyperf\XxlJob\Requests\RunRequest;
use Hyperf\XxlJob\Runtime\JobRunInfoStore;
use Hyperf\XxlJob\Runtime\RunningJobRegistry;
use Psr\Container\ContainerInterface;
use RuntimeException;
use Symfony\Component\Process\Exception\ProcessSignaledException;
use Symfony\Component\Process\Exception\ProcessTimedOutException;
use Symfony\Component\Process\Process;
use Throwable;

/**
 * @internal
 */
class JobExecutorProcess extends AbstractJobExecutor
{
    public function __construct(
        ContainerInterface $container,
        StdoutLoggerInterface $stdoutLogger,
        CallbackReporter $callbackReporter,
        JobExecutorLoggerInterface $jobExecutorLogger,
        Config $config,
        JobEventDispatcher $eventDispatcher,
        RunningJobRegistry $runningJobRegistry,
        JobRunInfoStore $runInfoStore,
        protected ProcessTreeKiller $processTreeKiller,
    ) {
        parent::__construct(
            $container,
            $stdoutLogger,
            $callbackReporter,
            $jobExecutorLogger,
            $config,
            $eventDispatcher,
            $runningJobRegistry,
            $runInfoStore,
        );
    }

    public function isRun(int $jobId): bool
    {
        $runProcess = $this->runningJobRegistry->get($jobId)?->process;
        if ($runProcess instanceof Process && $runProcess->isRunning()) {
            return true;
        }

        $info = $this->runInfoStore->get($jobId);
        if ($info === [] || $info['executorType'] !== JobRunInfoStore::TYPE_PROCESS) {
            return false;
        }
        if ($this->runInfoStore->isRun($info)) {
            return true;
        }
        $this->runInfoStore->remove($jobId, $info['logId']);
        return false;
    }

    public function kill(int $jobId, int $logId = 0, string $msg = ''): bool
    {
        $jobRun = $this->runningJobRegistry->get($jobId);
        $info = $this->runInfoStore->get($jobId);
        if ($jobRun === null) {
            if ($info === []) {
                return true;
            }
            $runRequest = $info['runRequest'];
            $runProcess = null;
        } else {
            $runRequest = $jobRun->request;
            $runProcess = $jobRun->process;
        }
        $currentLogId = $runRequest->getLogId();
        if ($logId > 0 && $logId !== $currentLogId) {
            // 终止旧 logId 时不能误伤同 jobId 已启动的新任务
            return true;
        }
        if ($info !== [] && $info['logId'] !== $currentLogId && ! $runProcess instanceof Process) {
            // 本地只剩旧请求且没有进程对象时，共享文件里的新 logId 不能作为旧任务的终止目标
            return true;
        }
        $logId = $currentLogId;

        if ($jobRun !== null && ! $runProcess instanceof Process) {
            $jobRun->requestCancel();
            if ($msg !== '') {
                $jobRun->markKillReported();
            }
            $deadline = microtime(true) + 2.0;
            while (! $jobRun->process instanceof Process && microtime(true) < $deadline) {
                $latestRun = $this->runningJobRegistry->get($jobId);
                if ($latestRun === null || $latestRun->request->getLogId() !== $logId) {
                    // 启动协程已在 start 前看到取消标记并退出，或短任务已收尾；未指定文案也必须补发回调
                    $this->runInfoStore->remove($jobId, $logId);
                    $cancelMessage = $msg !== '' ? $msg : CallbackMessage::STOP_BY_ADMIN;
                    JobContext::setJobLogId($logId);
                    $this->jobExecutorLogger->warning($cancelMessage);
                    $this->callbackReporter->failSafely($runRequest, $cancelMessage);
                    return true;
                }
                Coroutine::sleep(0.01);
            }
            $runProcess = $jobRun->process;
            $info = $this->runInfoStore->get($jobId);
            if (! $runProcess instanceof Process) {
                $jobRun->resetCancelRequest();
                if ($msg !== '') {
                    $jobRun->resetKillReported();
                }
            }
        } elseif ($jobRun === null
            && $info !== []
            && $info['executorType'] === JobRunInfoStore::TYPE_PROCESS
            && ($info['pid'] ?? null) === null
            && $this->runInfoStore->isRun($info)) {
            // 跨进程处于 put -> start -> updatePid 启动窗口时短暂等待 pid 发布，而非误判无法验证身份
            $deadline = microtime(true) + 2.0;
            while (($info['pid'] ?? null) === null && microtime(true) < $deadline) {
                Coroutine::sleep(0.01);
                $info = $this->runInfoStore->get($jobId);
                if ($info === [] || $info['logId'] !== $logId) {
                    return true;
                }
                if (! $this->runInfoStore->isRun($info)) {
                    break;
                }
            }
        }

        $pid = $runProcess instanceof Process ? $runProcess->getPid() : ($info['pid'] ?? null);
        if (! $runProcess instanceof Process) {
            if ($info === [] || $info['executorType'] !== JobRunInfoStore::TYPE_PROCESS) {
                return false;
            }
            if (! $this->runInfoStore->isRun($info)) {
                if ($this->runInfoStore->hasLiveProcess($info)) {
                    $this->stdoutLogger->error(sprintf('XXL-JOB JobId:%s LogId:%s process identity mismatch; refusing to kill a reused pid.', $jobId, $logId));
                    return false;
                }
                $this->runInfoStore->remove($jobId, $logId);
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
            $jobRun?->markKillReported();
        }

        try {
            $terminated = $this->processTreeKiller->killProcessTree($runProcess, $pid);
            if (! $terminated) {
                $stillRunning = $runProcess instanceof Process
                    ? $runProcess->isRunning()
                    : $this->runInfoStore->isRun($info);
                if ($stillRunning) {
                    $jobRun?->resetKillReported();
                    $this->stdoutLogger->error(sprintf('XXL-JOB JobId:%s LogId:%s could not be killed.', $jobId, $logId));
                    return false;
                }
            }
        } catch (Throwable $throwable) {
            $jobRun?->resetKillReported();
            $this->stdoutLogger->error($throwable->getMessage());
            return false;
        }

        $this->runInfoStore->remove($jobId, $logId);
        if ($msg !== '') {
            JobContext::setJobLogId($logId);
            $this->jobExecutorLogger->warning($msg);
            $this->callbackReporter->failSafely($runRequest, $msg);
        }
        return true;
    }

    public function run(RunRequest $request, ?callable $callback): void
    {
        $this->executeCommand($request);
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
        $cid = Coroutine::create(function () use ($command, $request) {
            $process = null;
            $failure = null;
            $jobRun = $this->resolveCurrentJobRun($request);
            try {
                JobContext::setJobLogId($request->getLogId());
                if ($jobRun?->isCancelRequested() ?? false) {
                    return;
                }
                // 先发布请求再启动子进程，快速结束的子进程也不会读到旧 logId 或半截文件
                $this->runInfoStore->put($request, JobRunInfoStore::TYPE_PROCESS);
                if ($jobRun?->isCancelRequested() ?? false) {
                    return;
                }
                $executorTimeout = $request->getExecutorTimeout();
                $process = new Process($command, timeout: null);
                $process->start();
                if ($jobRun !== null) {
                    $jobRun->process = $process;
                }
                if ($jobRun?->isCancelRequested() ?? false) {
                    $this->processTreeKiller->stopProcess($process);
                    return;
                }
                $pid = $process->getPid();
                // 进程可能快速退出，此时 getPid() 可以为 null；交给 wait() 获取真实退出状态而不是触发 TypeError
                if ($pid !== null && ! $this->runInfoStore->updatePid($request, $pid)) {
                    throw new XxlJobException('The job has been superseded by a new logId before its pid was published.');
                }
                $this->processTreeKiller->waitProcess($process, $executorTimeout > 0 ? (float) $executorTimeout : null);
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
                $failure = CallbackMessage::KILLED_RUNNING;
                $this->jobExecutorLogger->warning($failure);
            } catch (Throwable $throwable) {
                $failure = sprintf('XXL-JOB: JobId:%s LogId:%s %s', $request->getJobId(), $request->getLogId(), $throwable->getMessage());
            } finally {
                if ($failure !== null) {
                    if ($process instanceof Process) {
                        try {
                            $this->processTreeKiller->stopProcess($process);
                        } catch (Throwable $throwable) {
                            // 回收失败仍需继续回调和清理本 logId，不能让异常逃出 finally
                            $this->stdoutLogger->error($throwable->getMessage());
                        }
                    }
                    $this->stdoutLogger->warning($failure);
                    // 父进程只补失败结果；成功任务的业务回调由子进程负责，kill 路径则由 kill() 统一上报
                    if (! ($jobRun?->isKillReported() ?? false)) {
                        $this->callbackReporter->failSafely($request, $failure);
                    }
                }
                try {
                    $this->runInfoStore->remove($request->getJobId(), $request->getLogId());
                } catch (Throwable $throwable) {
                    $this->stdoutLogger->error($throwable->getMessage());
                } finally {
                    $this->runningJobRegistry->remove($request->getJobId(), $request->getLogId());
                }
            }
        });
        if ($cid < 0) {
            throw new RuntimeException('failed to create XXL-JOB process execution coroutine');
        }
    }
}
