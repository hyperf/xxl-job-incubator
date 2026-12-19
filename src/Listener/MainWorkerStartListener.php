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

namespace Hyperf\XxlJob\Listener;

use Hyperf\Codec\Json;
use Hyperf\Contract\StdoutLoggerInterface;
use Hyperf\Coordinator\Constants;
use Hyperf\Coordinator\CoordinatorManager;
use Hyperf\Coroutine\Coroutine;
use Hyperf\Event\Contract\ListenerInterface;
use Hyperf\Framework\Event\MainWorkerStart;
use Hyperf\Server\Event\MainCoroutineServerStart;
use Hyperf\XxlJob\Api\ApiRequest;
use Hyperf\XxlJob\Config;
use Hyperf\XxlJob\Exception\XxlJobException;
use Hyperf\XxlJob\Logger\JobExecutorFileLogger;
use Throwable;

class MainWorkerStartListener implements ListenerInterface
{
    public function __construct(
        protected Config $xxlConfig,
        protected StdoutLoggerInterface $logger,
        protected ApiRequest $apiRequest,
        protected JobExecutorFileLogger $jobExecutorFileLogger,
    ) {
    }

    public function listen(): array
    {
        return [
            MainWorkerStart::class,
            MainCoroutineServerStart::class,
        ];
    }

    public function process(object $event): void
    {
        if (! $this->xxlConfig->isEnable()) {
            return;
        }
        $this->deleteExpiredFiles($this->xxlConfig->getLogRetentionDays());
        $this->registerHeartbeat($this->xxlConfig->getAppName(), $this->xxlConfig->getClientUrl(), $this->xxlConfig->getHeartbeat());
    }

    protected function deleteExpiredFiles(int $logRetentionDays): void
    {
        if ($logRetentionDays < 3) {
            return;
        }
        Coroutine::create(function () use ($logRetentionDays) {
            while (true) {
                $this->cleanupExpiredFiles($logRetentionDays);
                if (CoordinatorManager::until(Constants::WORKER_EXIT)->yield(24 * 3600)) {
                    break;
                }
            }
        });
    }

    protected function cleanupExpiredFiles(int $logRetentionDays): void
    {
        try {
            $logDir = $this->xxlConfig->getLogFileDir();
            if ($logDir === '') {
                return;
            }
            $normalizedLogDir = rtrim($logDir, '/\\') . DIRECTORY_SEPARATOR;
            $this->logger->info('XXL-JOB delete expired files, log retention days : ' . $logRetentionDays);
            $logFiles = glob($normalizedLogDir . '{*.log,*.callback}', GLOB_BRACE) ?: [];
            $scriptDir = dirname($normalizedLogDir) . DIRECTORY_SEPARATOR . 'glue_scripts' . DIRECTORY_SEPARATOR;
            $scriptFiles = is_dir($scriptDir) ? (glob($scriptDir . '*') ?: []) : [];

            $cutoff = time() - $logRetentionDays * 24 * 3600;
            foreach (array_merge($logFiles, $scriptFiles) as $file) {
                if (! is_file($file)) {
                    continue;
                }
                $timestamp = @filemtime($file);
                if ($timestamp === false) {
                    $timestamp = @filectime($file);
                }
                if ($timestamp !== false && $timestamp < $cutoff && is_writable($file)) {
                    @unlink($file);
                }
            }
        } catch (Throwable $throwable) {
            $this->logger->error($throwable);
        }
    }

    protected function registerHeartbeat(string $appName, string $url, int $heartbeat): void
    {
        $interval = max(1, $heartbeat);
        $isFirstRegister = true;
        Coroutine::create(function () use ($appName, $url, $interval, &$isFirstRegister) {
            while (true) {
                try {
                    $this->registerOnce($appName, $url, $isFirstRegister);
                    $isFirstRegister = false;
                } catch (Throwable $throwable) {
                    $this->logger->error(sprintf('Failed to register XXL-JOB executor with message: %s', $throwable->getMessage()));
                }
                // 无论成功还是失败重试，均通过 WORKER_EXIT 协调器等待，确保停服时立即退出
                if (CoordinatorManager::until(Constants::WORKER_EXIT)->yield($interval)) {
                    break;
                }
            }
        });
    }

    protected function registerOnce(string $appName, string $url, bool $isFirstRegister): void
    {
        $response = $this->apiRequest->registry($appName, $url);
        $result = Json::decode((string) $response->getBody());
        if (is_array($result) && (int) ($result['code'] ?? 0) === 200) {
            if ($isFirstRegister) {
                $this->logger->info(sprintf('Register XXL-JOB app name [%s] is successful', $appName));
            } else {
                $this->logger->debug('XXL-JOB Executor heartbeat is successful');
            }
            return;
        }
        $msg = is_array($result) ? (string) ($result['msg'] ?? '') : '';
        throw new XxlJobException($msg !== '' ? $msg : 'Unexpected registry response from XXL-JOB admin.');
    }
}
