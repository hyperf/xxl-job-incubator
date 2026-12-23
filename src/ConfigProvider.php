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

namespace Hyperf\XxlJob;

use Hyperf\XxlJob\Api\ApiRequest;
use Hyperf\XxlJob\Api\ApiRequestFactory;
use Hyperf\XxlJob\Listener\BootAppRouteListener;
use Hyperf\XxlJob\Listener\MainWorkerStartListener;
use Hyperf\XxlJob\Listener\OnPipeMessageListener;
use Hyperf\XxlJob\Listener\OnShutdownListener;
use Hyperf\XxlJob\Logger\JobExecutorFileLogger;
use Hyperf\XxlJob\Logger\JobExecutorFileLoggerFactory;
use Hyperf\XxlJob\Logger\JobExecutorLoggerInterface;
use Hyperf\XxlJob\Process\JobDispatcherProcess;
use Psr\Log\LogLevel;

class ConfigProvider
{
    public function __invoke(): array
    {
        return [
            'dependencies' => [
                Config::class => ConfigFactory::class,
                ApiRequest::class => ApiRequestFactory::class,
                // hyperf/di does not support Recursive References yet, so use JobExecutorFileLoggerFactory instead of JobExecutorFileLogger.
                JobExecutorLoggerInterface::class => JobExecutorFileLoggerFactory::class,
                JobExecutorFileLogger::class => JobExecutorFileLoggerFactory::class,
            ],
            'listeners' => [
                BootAppRouteListener::class,
                MainWorkerStartListener::class,
                OnShutdownListener::class,
                OnPipeMessageListener::class,
            ],
            'annotations' => [
                'scan' => [
                    'paths' => [
                        __DIR__,
                    ],
                ],
            ],
            'publish' => [
                [
                    'id' => 'config',
                    'description' => 'The config for xxl_job.',
                    'source' => __DIR__ . '/../publish/xxl_job.php',
                    'destination' => BASE_PATH . '/config/autoload/xxl_job.php',
                ],
            ],
            'processes' => [
                JobDispatcherProcess::class,
            ],
            JobExecutorLoggerInterface::class => [
                'log_level' => [
                    LogLevel::ALERT,
                    LogLevel::CRITICAL,
                    LogLevel::DEBUG,
                    LogLevel::EMERGENCY,
                    LogLevel::ERROR,
                    LogLevel::INFO,
                    LogLevel::NOTICE,
                    LogLevel::WARNING,
                ],
            ],
        ];
    }
}
