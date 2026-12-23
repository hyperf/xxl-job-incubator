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

namespace Hyperf\XxlJob\Process;

use Hyperf\Contract\StdoutLoggerInterface;
use Hyperf\Coroutine\Coroutine;
use Hyperf\Engine\Constant;
use Hyperf\Process\AbstractProcess;
use Hyperf\Process\ProcessManager;
use Hyperf\XxlJob\Api\CallbackMessage;
use Hyperf\XxlJob\Config;
use Hyperf\XxlJob\Delivery\JobPipeFileStore;
use Hyperf\XxlJob\Infrastructure\Engine\RuntimeEnvironment;
use Hyperf\XxlJob\Runtime\DispatcherState;
use Hyperf\XxlJob\Service\JobSerialExecutionService;
use Psr\Container\ContainerInterface;
use Throwable;

/**
 * @internal
 */
class JobDispatcherProcess extends AbstractProcess
{
    public const JOB_DISPATCHER_NAME = 'xxl-job-dispatcher';

    public const RECV_LENGTH = 65535;

    public string $name = self::JOB_DISPATCHER_NAME;

    public int $nums = 1;

    protected int $recvLength = self::RECV_LENGTH;

    protected Config $xxlConfig;

    protected ?StdoutLoggerInterface $stdoutLogger = null;

    protected int $startedAt = 0;

    protected ?JobSerialExecutionService $jobSerialExecutionService = null;

    protected ?JobPipeFileStore $pipeFileStore = null;

    protected ?DispatcherState $dispatcherState = null;

    protected int $shutdownTimeout = 30;

    public function __construct(ContainerInterface $container)
    {
        parent::__construct($container);
        // BootProcessListener 在 Master 进程调用 isEnable() 前就会实例化进程类，
        // 构造期只解析 Config，避免 enable=false 或 fork 前提前拉起执行器树
        $this->xxlConfig = $container->get(Config::class);
    }

    public function isEnable($server): bool
    {
        if (! $this->xxlConfig->isEnable()) {
            return false;
        }
        // 协程风格服务下没有独立的 dispatcher 进程与 pipe，不绑定本进程以免误触发 max_process_lifetime 停机逻辑
        if ($server !== null && Constant::isCoroutineServer($server)) {
            return false;
        }
        return true;
    }

    public function handle(): void
    {
        if (! $this->hasDispatcherProcess()) {
            // 双重保护：无独立 dispatcher 进程时跳过重启计时与状态切换，不误杀协程风格服务内联任务
            $this->dispatcherState()->accept();
            while (ProcessManager::isRunning()) {
                Coroutine::sleep(1);
            }
            return;
        }

        try {
            // dispatcher 异常退出可能留下未消费的大消息，重启只清理超过宽限期的本应用文件
            $this->pipeFileStore()->cleanup();
        } catch (Throwable $throwable) {
            $this->stdoutLogger()->error($throwable->getMessage());
        }
        $this->dispatcherState()->accept();
        $this->startedAt = time();
        $maxLifetime = $this->xxlConfig->getMaxProcessLifetime();

        $this->stdoutLogger()->info(sprintf(
            'XXL-JOB dispatcher process started, max lifetime: %d seconds (%s restart)',
            $maxLifetime,
            $maxLifetime > 0 ? $this->formatDuration($maxLifetime) : 'never'
        ));

        // Keep original behavior when auto-restart is disabled
        if ($maxLifetime <= 0) {
            while (ProcessManager::isRunning()) {
                Coroutine::sleep(1);
            }
            $this->gracefulShutdown();
            return;
        }

        while (ProcessManager::isRunning()) {
            Coroutine::sleep(1);

            $elapsed = time() - $this->startedAt;
            if ($elapsed < $maxLifetime) {
                continue;
            }

            $this->stdoutLogger()->info(sprintf(
                'XXL-JOB dispatcher process ran %s, reached max lifetime, shutting down',
                $this->formatDuration($elapsed),
            ));
            $this->gracefulShutdown();
            return;
        }

        $this->gracefulShutdown();
    }

    protected function gracefulShutdown(): void
    {
        $this->dispatcherState()->stopAccepting();
        $shutdownStartedAt = time();
        while ($this->jobSerialExecutionService()->hasPendingJobs()) {
            if (time() - $shutdownStartedAt >= $this->shutdownTimeout) {
                $this->stdoutLogger()->warning('XXL-JOB dispatcher graceful shutdown timed out, failing unfinished jobs');
                try {
                    // 超时退出前必须告知 admin，不能让运行中和排队日志永久停在 running
                    $this->jobSerialExecutionService()->failPendingJobs(CallbackMessage::SHUTDOWN_TIMEOUT);
                } catch (Throwable $throwable) {
                    $this->stdoutLogger()->error($throwable->getMessage());
                }
                return;
            }
            Coroutine::sleep(1);
        }

        $this->stdoutLogger()->info('XXL-JOB dispatcher process: no running or queued jobs, exiting safely');
    }

    protected function stdoutLogger(): StdoutLoggerInterface
    {
        return $this->stdoutLogger ??= $this->container->get(StdoutLoggerInterface::class);
    }

    protected function jobSerialExecutionService(): JobSerialExecutionService
    {
        return $this->jobSerialExecutionService ??= $this->container->get(JobSerialExecutionService::class);
    }

    protected function pipeFileStore(): JobPipeFileStore
    {
        return $this->pipeFileStore ??= $this->container->get(JobPipeFileStore::class);
    }

    protected function dispatcherState(): DispatcherState
    {
        return $this->dispatcherState ??= $this->container->get(DispatcherState::class);
    }

    protected function hasDispatcherProcess(): bool
    {
        if (! $this->container->has(RuntimeEnvironment::class)) {
            return true;
        }
        return $this->container->get(RuntimeEnvironment::class)->hasDispatcherProcess();
    }

    private function formatDuration(int $seconds): string
    {
        if ($seconds < 60) {
            return $seconds . 's';
        }
        if ($seconds < 3600) {
            return intdiv($seconds, 60) . 'min';
        }
        return intdiv($seconds, 3600) . 'h';
    }
}
