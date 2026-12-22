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

namespace Hyperf\XxlJob\Service;

use Hyperf\Contract\StdoutLoggerInterface;
use Hyperf\Coroutine\Coroutine;
use Hyperf\XxlJob\Api\CallbackMessage;
use Hyperf\XxlJob\Api\CallbackReporter;
use Hyperf\XxlJob\Exception\XxlJobException;
use Hyperf\XxlJob\Glue\GlueHandlerManager;
use Hyperf\XxlJob\Requests\RunRequest;
use Hyperf\XxlJob\Runtime\DispatcherState;
use Hyperf\XxlJob\Runtime\JobRunInfoStore;
use Hyperf\XxlJob\Runtime\RunningJobRegistry;
use Throwable;

/**
 * @internal
 */
class JobSerialExecutionService
{
    protected SerialQueue $serialQueue;

    protected CoverEarlyQueue $coverEarlyQueue;

    /**
     * @var array<int, RunRequest> 已出队但尚未执行完成或完成回调的请求
     */
    protected array $processing = [];

    public function __construct(
        protected GlueHandlerManager $glueHandlerManager,
        protected CallbackReporter $callbackReporter,
        protected JobKiller $jobKiller,
        protected RunningJobRegistry $runningJobRegistry,
        protected JobRunInfoStore $runInfoStore,
        protected DispatcherState $dispatcherState,
        protected StdoutLoggerInterface $stdoutLogger,
    ) {
        $this->serialQueue = new SerialQueue();
        $this->coverEarlyQueue = new CoverEarlyQueue();
    }

    public function handle(?RunRequest $runRequest = null, int $killJobId = 0): void
    {
        // kill job
        if ($killJobId > 0) {
            $this->sendKillMsg($killJobId);
            $this->serialQueue->remove($killJobId);
            $this->coverEarlyQueue->remove($killJobId);
            $running = $this->runningJobRegistry->get($killJobId);
            $logId = $running?->request->getLogId() ?? 0;
            // 本地登记为空不代表其他 worker 没有运行任务，kill 必须继续查询共享运行信息
            if ($this->jobKiller->kill($killJobId, $logId, CallbackMessage::STOP_BY_ADMIN) === false) {
                throw new XxlJobException(sprintf('JobId:%s could not be killed in the target process.', $killJobId));
            }
            return;
        }

        // run job
        if ($runRequest === null) {
            throw new XxlJobException('RunRequest or valid killJobId is required.');
        }
        if (! $this->dispatcherState->isAcceptingJobs()) {
            // max_process_lifetime 进入退出阶段后不再接单，避免进程永远等不到队列清空
            $this->processing[$runRequest->getLogId()] = $runRequest;
            try {
                $this->callbackReporter->fail($runRequest, CallbackMessage::SHUTTING_DOWN);
            } finally {
                unset($this->processing[$runRequest->getLogId()]);
            }
            return;
        }
        $jobId = $runRequest->getJobId();
        $running = $this->runningJobRegistry->get($jobId);
        // 丢弃后续调度
        if ($runRequest->isCoverLater() && $running !== null) {
            $this->callbackReporter->fail($runRequest, CallbackMessage::DISCARD_LATER);
            return;
        }
        // 覆盖之前调度
        if ($runRequest->isCoverEarly()) {
            if (! $this->coverEarlyQueue->push($jobId, $runRequest, 5.0)) {
                $this->callbackReporter->fail($runRequest, CallbackMessage::COVER_EARLY_QUEUE_FULL);
                return;
            }
            $this->coverEarlyJobLoop($jobId);
            return;
        }
        $this->pushJob($jobId, $runRequest);
    }

    public function hasPendingJobs(): bool
    {
        return $this->processing !== []
            || $this->runningJobRegistry->runningJobIds() !== []
            || $this->serialQueue->hasPending()
            || $this->coverEarlyQueue->hasPending();
    }

    public function failPendingJobs(string $message): void
    {
        $requests = $this->processing;
        $runningToKill = [];
        foreach ($this->runningJobRegistry->runningJobIds() as $jobId) {
            $jobRun = $this->runningJobRegistry->get($jobId);
            if ($jobRun === null) {
                continue;
            }
            $request = $jobRun->request;
            $requests[$request->getLogId()] = $request;
            if ($jobRun->process !== null || $jobRun->coroutineId !== null || $this->runInfoStore->get($jobId) !== []) {
                $runningToKill[$jobId] = $request->getLogId();
            }
        }
        foreach ($this->serialQueue->drainAll() as $request) {
            $requests[$request->getLogId()] = $request;
        }
        foreach ($this->coverEarlyQueue->drainAll() as $request) {
            $requests[$request->getLogId()] = $request;
        }
        $this->processing = [];

        foreach ($runningToKill as $jobId => $logId) {
            try {
                // 超时退出前主动终止正在运行的任务，避免子进程成为孤儿继续执行
                $this->jobKiller->kill($jobId, $logId);
            } catch (Throwable) {
                // 终止异常不能阻断后续向 admin 补发失败回调
            }
        }

        $this->callbackReporter->failMany(array_values($requests), $message);
    }

    protected function coverEarlyJobLoop(int $jobId): void
    {
        if ($this->coverEarlyQueue->isStarted($jobId)) {
            return;
        }
        $channel = $this->coverEarlyQueue->channel($jobId);
        if (! $channel) {
            return;
        }
        $this->coverEarlyQueue->markStarted($jobId);

        Coroutine::create(function () use ($jobId, $channel) {
            try {
                while ($this->coverEarlyQueue->isCurrent($jobId, $channel)) {
                    if ($channel->length() > 1) {
                        $runRequest = $channel->pop(60);
                        if (! $runRequest instanceof RunRequest) {
                            return;
                        }
                        $this->processing[$runRequest->getLogId()] = $runRequest;
                        Coroutine::create(function () use ($runRequest) {
                            try {
                                $this->callbackReporter->failSafely($runRequest, CallbackMessage::COVER_EARLY);
                            } finally {
                                unset($this->processing[$runRequest->getLogId()]);
                            }
                        });
                    } else {
                        Coroutine::sleep(1);
                    }
                }
            } catch (Throwable $throwable) {
                $this->stdoutLogger->error($throwable->getMessage());
            } finally {
                $this->coverEarlyQueue->remove($jobId, $channel);
            }
        });

        Coroutine::create(function () use ($jobId, $channel) {
            try {
                while (true) {
                    $runRequest = $channel->pop(60);
                    if (! $runRequest instanceof RunRequest) {
                        return;
                    }
                    $this->processing[$runRequest->getLogId()] = $runRequest;
                    try {
                        if (! $this->coverEarlyQueue->isCurrent($jobId, $channel)) {
                            // 请求虽已出队，但 kill 已使本代失效，不能再转入普通队列执行
                            $this->callbackReporter->fail($runRequest, CallbackMessage::KILLED_IN_QUEUE);
                            return;
                        }
                        // 若此前存在串行排队的旧任务，COVER_EARLY 也应将其覆盖清空
                        $this->drainSerialQueue($jobId, CallbackMessage::COVER_EARLY);
                        $running = $this->runningJobRegistry->get($jobId);
                        if ($running !== null) {
                            $runningLogId = $running->request->getLogId();
                            if ($this->jobKiller->kill($jobId, $runningLogId, CallbackMessage::COVER_EARLY) === false) {
                                $this->callbackReporter->fail($runRequest, CallbackMessage::COVER_EARLY_KILL_FAILED);
                                continue;
                            }
                            // kill 只代表已发起终止；旧任务未收尾前不能启动新任务，避免同 jobId 并发
                            if (! $this->runningJobRegistry->wait($runningLogId, 6)) {
                                $this->callbackReporter->fail($runRequest, CallbackMessage::COVER_EARLY_WAIT_TIMEOUT);
                                continue;
                            }
                        }
                        if (! $this->coverEarlyQueue->isCurrent($jobId, $channel)) {
                            $this->callbackReporter->fail($runRequest, CallbackMessage::KILLED_IN_QUEUE);
                            return;
                        }
                        if ($channel->length() > 0) {
                            $this->callbackReporter->fail($runRequest, CallbackMessage::COVER_EARLY);
                            continue;
                        }
                        $this->pushJob($jobId, $runRequest);
                    } catch (Throwable $throwable) {
                        $message = sprintf(
                            'XXL-JOB JobId:%s LogId:%s cover early failed: %s',
                            $runRequest->getJobId(),
                            $runRequest->getLogId(),
                            $throwable->getMessage()
                        );
                        $this->stdoutLogger->error($message);
                        // 异常必须就地消化并补发 500，避免当前请求丢回调或异常逃出协程根打崩 dispatcher
                        $this->callbackReporter->failSafely($runRequest, $message);
                    } finally {
                        unset($this->processing[$runRequest->getLogId()]);
                    }
                }
            } finally {
                $this->coverEarlyQueue->remove($jobId, $channel);
            }
        });
    }

    protected function loop(int $jobId): void
    {
        if ($this->serialQueue->isStarted($jobId)) {
            return;
        }
        $channel = $this->serialQueue->channel($jobId);
        if (! $channel) {
            return;
        }
        $this->serialQueue->markStarted($jobId);

        // loop 只消费启动时的 Channel；kill 后重建的同 jobId Channel 属于新一代，不能混用
        Coroutine::create(function () use ($jobId, $channel) {
            try {
                while (true) {
                    $runRequest = $channel->pop(60);
                    if (! $runRequest instanceof RunRequest) {
                        return;
                    }
                    $this->processing[$runRequest->getLogId()] = $runRequest;
                    try {
                        try {
                            $this->glueHandlerManager->handle($runRequest->getGlueType(), $runRequest);
                        } catch (Throwable $throwable) {
                            // 分发异常必须就地消化：这里是 dispatcher 里的协程根，逃出去会直接杀掉整个进程
                            $this->handleDispatchFailure($runRequest, $throwable);
                            continue;
                        }
                        $this->runningJobRegistry->wait($runRequest->getLogId());
                    } finally {
                        // 排队计数可能已转交给 RunningJobRegistry；只有执行及失败回调都结束才移除分发中标记
                        unset($this->processing[$runRequest->getLogId()]);
                    }
                }
            } finally {
                $this->serialQueue->remove($jobId, $channel);
            }
        });
    }

    /**
     * 分发失败时兜底：清运行登记并补发 500，避免整个 dispatcher 陪葬、admin 日志永久停在 running。
     */
    protected function handleDispatchFailure(RunRequest $runRequest, Throwable $throwable): void
    {
        $message = sprintf(
            'XXL-JOB JobId:%s LogId:%s dispatch failed: %s',
            $runRequest->getJobId(),
            $runRequest->getLogId(),
            $throwable->getMessage()
        );
        $this->stdoutLogger->error($message);

        $this->runningJobRegistry->remove($runRequest->getJobId(), $runRequest->getLogId());
        // admin 不可达时只记录：回调失败不能反过来打断该 jobId 的串行队列
        $this->callbackReporter->failSafely($runRequest, $message);
    }

    protected function sendKillMsg(int $jobId): void
    {
        $requests = array_merge(
            $this->serialQueue->drain($jobId),
            $this->coverEarlyQueue->drain($jobId),
        );
        if ($requests !== []) {
            $this->callbackReporter->failMany($requests, CallbackMessage::KILLED_IN_QUEUE);
        }
    }

    protected function drainSerialQueue(int $jobId, string $message): void
    {
        $requests = $this->serialQueue->drain($jobId);
        if ($requests !== []) {
            try {
                $this->callbackReporter->failMany($requests, $message);
            } catch (Throwable $throwable) {
                // 清空旧串行队列时的回调失败不能阻断后续 kill 旧任务或投递新任务
                $this->stdoutLogger->error(sprintf('XXL-JOB JobId:%s failed to callback drained serial queue: %s', $jobId, $throwable->getMessage()));
            }
        }
    }

    protected function pushJob(int $jobId, RunRequest $runRequest): void
    {
        if (! $this->serialQueue->push($jobId, $runRequest, 5.0)) {
            // Channel 满且超时，回调失败通知 Admin，防止任务静默丢失
            $this->callbackReporter->fail($runRequest, CallbackMessage::QUEUE_FULL);
            return;
        }
        $this->loop($jobId);
    }
}
