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

namespace Hyperf\XxlJob\Runtime;

use Hyperf\XxlJob\Config;

use const DIRECTORY_SEPARATOR;

/**
 * @internal
 */
final class RuntimePaths
{
    public function __construct(private Config $config)
    {
    }

    public function logDir(): string
    {
        return $this->config->getNormalizedLogFileDir();
    }

    public function logFile(int $logId): string
    {
        return $this->logDir() . $logId . '.log';
    }

    public function runInfoFile(int $jobId): string
    {
        return $this->logDir() . sprintf('jobId_%s.info', $jobId);
    }

    public function runInfoLock(int $jobId): string
    {
        return $this->runInfoFile($jobId) . '.lock';
    }

    public function callbackMarker(int $logId): string
    {
        return $this->logDir() . sprintf('logId_%s.callback', $logId);
    }

    public function glueScriptDir(): string
    {
        $logDir = $this->logDir();
        if ($logDir === '') {
            return '';
        }
        return dirname($logDir) . DIRECTORY_SEPARATOR . 'glue_scripts' . DIRECTORY_SEPARATOR;
    }

    public function glueScriptFile(int $jobId, int $glueUpdateTime, string $suffix): string
    {
        return $this->glueScriptDir() . $jobId . '-' . $glueUpdateTime . $suffix;
    }

    public function pipeDir(): string
    {
        // 同一台机器可能运行多个执行器，目录按应用名与日志目录隔离，启动清理不能误删其他实例消息
        return sys_get_temp_dir() . '/xxl_job_pipe_' . md5($this->config->getAppName() . '|' . $this->config->getLogFileDir());
    }

    public function pipeReplyFile(string $replyId): string
    {
        return $this->pipeDir() . '/reply_' . $replyId;
    }

    /**
     * 过期清理用的 glob 模式列表。
     *
     * @return string[]
     */
    public function expirablePatterns(): array
    {
        $logDir = $this->logDir();
        if ($logDir === '') {
            return [];
        }
        $patterns = [
            $logDir . '*.log',
            $logDir . '*.callback',
        ];
        $scriptDir = $this->glueScriptDir();
        if ($scriptDir !== '' && is_dir($scriptDir)) {
            $patterns[] = $scriptDir . '*';
        }
        return $patterns;
    }
}
