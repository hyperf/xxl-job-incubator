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
use Hyperf\ExceptionHandler\Formatter\FormatterInterface;
use Hyperf\XxlJob\Api\CallbackMessage;
use Hyperf\XxlJob\Api\CallbackReporter;
use Hyperf\XxlJob\Config;
use Hyperf\XxlJob\Context\JobContext;
use Hyperf\XxlJob\Event\AfterJobRun;
use Hyperf\XxlJob\Event\BeforeJobRun;
use Hyperf\XxlJob\Logger\JobExecutorLoggerInterface;
use Hyperf\XxlJob\Requests\RunRequest;
use Hyperf\XxlJob\Runtime\JobRun;
use Hyperf\XxlJob\Runtime\JobRunInfoStore;
use Hyperf\XxlJob\Runtime\RunningJobRegistry;
use Psr\Container\ContainerInterface;
use Symfony\Component\Process\Exception\ProcessSignaledException;
use Symfony\Component\Process\Exception\ProcessTimedOutException;
use Throwable;

/**
 * @internal
 */
abstract class AbstractJobExecutor implements JobExecutorInterface
{
    public function __construct(
        protected ContainerInterface $container,
        protected StdoutLoggerInterface $stdoutLogger,
        protected CallbackReporter $callbackReporter,
        protected JobExecutorLoggerInterface $jobExecutorLogger,
        protected Config $config,
        protected JobEventDispatcher $eventDispatcher,
        protected RunningJobRegistry $runningJobRegistry,
        protected JobRunInfoStore $runInfoStore,
    ) {
    }

    public function isRun(int $jobId): bool
    {
        return $this->runningJobRegistry->has($jobId);
    }

    /*
     * Bean final execute method
     */
    public function execute(RunRequest $request, callable $callback): void
    {
        $jobRun = $this->resolveCurrentJobRun($request);
        try {
            JobContext::setJobLogId($request->getLogId());
            if ($jobRun !== null) {
                $jobRun->coroutineId = Coroutine::id();
            }
            // BeforeJobRun
            $this->eventDispatcher->dispatch(new BeforeJobRun($request));
            JobContext::setRunRequest($request);
            $this->jobExecutorLogger->info(sprintf('Beginning, with params: %s', $request->getExecutorParams() ?: '[NULL]'));

            $callback($request);

            if ($jobRun?->isCancelRequested() ?? false) {
                return;
            }
            $this->jobExecutorLogger->info('Finished');
            $this->callbackReporter->success($request);
        } catch (ProcessSignaledException $e) {
            $message = sprintf('XXL-JOB: JobId:%s LogId:%s warning:%s', $request->getJobId(), $request->getLogId(), $e->getMessage());
            $this->stdoutLogger->warning($message);
            if (! ($jobRun?->isKillReported() ?? false)) {
                // 非主动 kill（如 OOM / 运维外部信号）终止脚本时必须补发失败回调，避免 Admin 永久停在 running
                $this->jobExecutorLogger->error($message);
                $this->callbackReporter->failSafely($request, $message);
            }
        } catch (ProcessTimedOutException) {
            $msg = CallbackMessage::KILLED_RUNNING;
            $this->jobExecutorLogger->warning($msg);
            $this->stdoutLogger->warning($msg . ' JobId:' . $request->getJobId());
            $this->callbackReporter->fail($request, $msg);
        } catch (Throwable $throwable) {
            $message = $throwable->getMessage();
            if ($this->container->has(FormatterInterface::class)) {
                $formatter = $this->container->get(FormatterInterface::class);
                $message = $formatter->format($throwable);
            }
            $this->jobExecutorLogger->error($message);
            if (! ($jobRun?->isKillReported() ?? false)) {
                $this->callbackReporter->fail($request, $message);
            }
            // kill 已声明负责本次回调时，取消异常只记录日志，避免同一 logId 再上报一次
            throw $throwable;
        } finally {
            $this->runningJobRegistry->remove($request->getJobId(), $request->getLogId());
            // AfterJobRun
            $this->eventDispatcher->dispatch(new AfterJobRun($request));
        }
    }

    protected function resolveCurrentJobRun(RunRequest $request): ?JobRun
    {
        $jobRun = $this->runningJobRegistry->get($request->getJobId());
        if ($jobRun !== null && $jobRun->request->getLogId() === $request->getLogId()) {
            return $jobRun;
        }
        return null;
    }
}
