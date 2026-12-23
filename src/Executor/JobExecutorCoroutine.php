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
use Hyperf\XxlJob\Infrastructure\Engine\RuntimeEnvironment;
use Hyperf\XxlJob\Logger\JobExecutorLoggerInterface;
use Hyperf\XxlJob\Requests\RunRequest;
use Hyperf\XxlJob\Runtime\JobRunInfoStore;
use Hyperf\XxlJob\Runtime\RunningJobRegistry;
use Psr\Container\ContainerInterface;
use RuntimeException;
use Throwable;

/**
 * @internal
 */
class JobExecutorCoroutine extends AbstractJobExecutor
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
        protected RuntimeEnvironment $runtimeEnvironment,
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
        if ($this->runningJobRegistry->has($jobId)) {
            return true;
        }
        $info = $this->runInfoStore->get($jobId);
        if ($info === [] || $info['executorType'] !== JobRunInfoStore::TYPE_COROUTINE) {
            return false;
        }
        if ($this->runInfoStore->isRun($info)) {
            return true;
        }
        // 属主进程已消失时清理残留，避免 dispatcher 重启后永久判忙
        $this->runInfoStore->remove($jobId, $info['logId']);
        return false;
    }

    public function kill(int $jobId, int $logId = 0, string $msg = ''): bool
    {
        $jobRun = $this->runningJobRegistry->get($jobId);
        if ($jobRun === null) {
            $info = $this->runInfoStore->get($jobId);
            if ($info === []) {
                return true;
            }
            if ($logId > 0 && $info['logId'] !== $logId) {
                // 终止旧 logId 时不能误伤共享文件里同 jobId 的新一代运行
                return true;
            }
            if ($info['executorType'] === JobRunInfoStore::TYPE_COROUTINE && ! $this->runInfoStore->isRun($info)) {
                $this->runInfoStore->remove($jobId, $info['logId']);
                return true;
            }
            // 其他 worker 不能使用文件里的 cid 取消本进程协程，必须明确报告终止失败
            $this->stdoutLogger->error(sprintf('XXL-JOB JobId:%s LogId:%s is not running in the current process.', $jobId, $logId));
            return false;
        }
        if ($logId > 0 && $jobRun->request->getLogId() !== $logId) {
            // 终止旧 logId 时不能误伤同 jobId 已启动的新任务
            return true;
        }
        $cid = $jobRun->coroutineId;
        if (! is_int($cid) || $cid <= 0) {
            // 没有本进程协程 ID 时不能声称已终止，尤其不能对 exists(null) 继续调用
            $this->stdoutLogger->error(sprintf('XXL-JOB JobId:%s LogId:%s cannot be killed without a local coroutine id.', $jobId, $logId));
            return false;
        }
        if (! $this->runtimeEnvironment->supportsCoroutineCancel()) {
            $this->stdoutLogger->error('the current mode does not support killing jobs');
            return false;
        }
        if ($msg !== '') {
            // 取消产生的 CanceledException 由当前 kill 统一回调，执行协程不再重复上报堆栈
            $jobRun->markKillReported();
        }
        $cancelled = $this->runtimeEnvironment->cancelCoroutine(
            $cid,
            5.0,
            fn (string $error) => $this->stdoutLogger->error($error),
        );
        if (! $cancelled) {
            $jobRun->resetKillReported();
            $this->stdoutLogger->error(sprintf('XXL-JOB JobId:%s LogId:%s could not be killed.', $jobId, $logId));
            return false;
        }

        if ($msg !== '') {
            JobContext::setJobLogId($logId);
            $this->jobExecutorLogger->warning($msg);
            $this->callbackReporter->failSafely($jobRun->request, $msg);
        }
        return true;
    }

    public function run(RunRequest $request, ?callable $callback): void
    {
        $published = false;
        try {
            $this->runInfoStore->put($request, JobRunInfoStore::TYPE_COROUTINE);
            $published = true;
            $executorTimeout = $request->getExecutorTimeout();
            if ($executorTimeout > 0) {
                $watcherCid = Coroutine::create(function () use ($request) {
                    $this->watchTimeout($request);
                });
                if ($watcherCid < 0) {
                    throw new RuntimeException('failed to create XXL-JOB timeout watcher coroutine');
                }
            }

            $cid = Coroutine::create(function () use ($request, $callback) {
                try {
                    $this->execute($request, $callback);
                } finally {
                    // 只清理本 logId；旧任务收尾可能晚于新一代信息发布
                    $this->runInfoStore->remove($request->getJobId(), $request->getLogId());
                }
            });
            if ($cid < 0) {
                throw new RuntimeException('failed to create XXL-JOB execution coroutine');
            }
        } catch (Throwable $throwable) {
            if ($published) {
                $this->runInfoStore->remove($request->getJobId(), $request->getLogId());
            }
            throw $throwable;
        }
    }

    protected function watchTimeout(RunRequest $request): void
    {
        try {
            $result = $this->runningJobRegistry->wait($request->getLogId(), $request->getExecutorTimeout());
            if ($result === false && ! $this->kill($request->getJobId(), $request->getLogId(), CallbackMessage::KILLED_RUNNING)) {
                throw new RuntimeException('the running job could not be killed');
            }
        } catch (Throwable $throwable) {
            // watcher 在独立协程运行：终止失败必须回调，但异常不能逃出协程根打死 dispatcher
            $message = sprintf(
                'XXL-JOB JobId:%s LogId:%s timeout watcher failed: %s',
                $request->getJobId(),
                $request->getLogId(),
                $throwable->getMessage()
            );
            $this->stdoutLogger->error($message);
            $this->callbackReporter->failSafely($request, $message);
        }
    }
}
