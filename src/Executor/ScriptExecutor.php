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
use Symfony\Component\Process\Process;
use Throwable;

/**
 * GLUE 脚本任务独立执行器。
 *
 * @internal
 */
class ScriptExecutor extends AbstractJobExecutor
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
        if ($info === [] || $info['executorType'] !== JobRunInfoStore::TYPE_SCRIPT) {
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
            return true;
        }
        if ($info !== [] && $info['logId'] !== $currentLogId && ! $runProcess instanceof Process) {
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
            && $info['executorType'] === JobRunInfoStore::TYPE_SCRIPT
            && ($info['pid'] ?? null) === null
            && $this->runInfoStore->isRun($info)) {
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
            if ($info === [] || $info['executorType'] !== JobRunInfoStore::TYPE_SCRIPT) {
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
            if (($info['pidStartTime'] ?? null) === null) {
                $this->stdoutLogger->error(sprintf('XXL-JOB JobId:%s LogId:%s cannot verify the process identity.', $jobId, $logId));
                return false;
            }
        }

        if ($msg !== '') {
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
        $cid = Coroutine::create(function () use ($request, $callback) {
            $this->execute($request, $callback);
        });
        if ($cid < 0) {
            throw new RuntimeException('failed to create XXL-JOB script execution coroutine');
        }
    }

    /**
     * @param string[] $command
     */
    public function runCommand(RunRequest $request, array $command): void
    {
        $this->run($request, function (RunRequest $req) use ($command): void {
            $this->executeScriptProcess($req, $command);
        });
    }

    /**
     * @param string[] $command
     */
    public function executeScriptProcess(RunRequest $request, array $command): void
    {
        $executorTimeout = $request->getExecutorTimeout();
        $process = new Process($command, timeout: null);
        $jobRun = $this->resolveCurrentJobRun($request);
        try {
            if ($jobRun?->isCancelRequested() ?? false) {
                return;
            }
            $this->runInfoStore->put($request, JobRunInfoStore::TYPE_SCRIPT);
            if ($jobRun?->isCancelRequested() ?? false) {
                return;
            }
            $process->start();
            if ($jobRun !== null) {
                $jobRun->process = $process;
            }
            if ($jobRun?->isCancelRequested() ?? false) {
                $this->processTreeKiller->stopProcess($process);
                return;
            }
            $pid = $process->getPid();
            // 短脚本可能已快速退出，getPid() 为 null 时交给 wait() 获取真实退出状态
            if ($pid !== null && ! $this->runInfoStore->updatePid($request, $pid)) {
                throw new XxlJobException('The script job has been superseded by a new logId before its pid was published.');
            }
            $this->processTreeKiller->waitProcess($process, $executorTimeout > 0 ? (float) $executorTimeout : null, function ($type, $buffer): void {
                $buffer = trim($buffer);
                if ($type === Process::ERR) {
                    $this->jobExecutorLogger->error($buffer);
                } else {
                    $this->jobExecutorLogger->info($buffer);
                }
            });
            if (! $process->isSuccessful()) {
                $message = trim($process->getErrorOutput());
                throw new XxlJobException($message !== '' ? $message : sprintf('Script exited with code %s.', $process->getExitCode() ?? 'unknown'));
            }
        } catch (Throwable $throwable) {
            try {
                // info 发布失败时子进程可能仍在运行，必须先回收再把异常交给上层补 500
                $this->processTreeKiller->stopProcess($process);
            } catch (Throwable $stopError) {
                $this->stdoutLogger->error($stopError->getMessage());
            }
            throw $throwable;
        } finally {
            // RunningJobRegistry 由外层 AbstractJobExecutor::execute() 在回调完成后、AfterJobRun 之前统一清理
            $this->runInfoStore->remove($request->getJobId(), $request->getLogId());
        }
    }
}
