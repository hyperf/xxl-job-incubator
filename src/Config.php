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

/**
 * XXL-JOB 执行器配置对象。
 *
 * 所有 setter 仅供 ConfigFactory 与测试使用，业务代码与内部服务应将其视为只读。
 */
class Config
{
    private bool $enable = false;

    private string $baseUri = 'http://127.0.0.1:8080';

    private string $accessToken = '';

    private string $serverUrlPath = '';

    private array $guzzleConfig = [
        'headers' => [
            'charset' => 'UTF-8',
        ],
        'timeout' => 10,
    ];

    private string $appName = '';

    private string $clientUrl = '';

    private int $heartbeat = 30;

    private string $executorServerHost = '';

    private int $executorServerPort = 9501;

    private string $executorServerPrefixUrl = '';

    private int $logRetentionDays = -1;

    private array $startCommand = [];

    private string $logFileDir = '';

    private string $executionMode = '';

    /** Max lifetime of the dispatcher process in seconds, 0 = never restart */
    private int $maxProcessLifetime = 0;

    /** 是否允许 GLUE（非 BEAN）任务，关闭后仅允许 BEAN */
    private bool $glueEnabled = true;

    public function getExecutionMode(): string
    {
        return $this->executionMode;
    }

    public function setExecutionMode(string $executionMode): void
    {
        $this->executionMode = $executionMode;
    }

    public function isEnable(): bool
    {
        return $this->enable;
    }

    public function setEnable(bool $enable): Config
    {
        $this->enable = $enable;
        return $this;
    }

    public function getBaseUri(): string
    {
        return $this->baseUri;
    }

    public function setBaseUri(string $baseUri): Config
    {
        $this->baseUri = $baseUri;
        return $this;
    }

    public function getAccessToken(): string
    {
        return $this->accessToken;
    }

    public function setAccessToken(string $accessToken): Config
    {
        $this->accessToken = $accessToken;
        return $this;
    }

    public function getServerUrlPath(): string
    {
        return $this->serverUrlPath;
    }

    public function setServerUrlPath(string $serverUrlPath): Config
    {
        $this->serverUrlPath = $serverUrlPath;
        return $this;
    }

    public function getGuzzleConfig(): array
    {
        return $this->guzzleConfig;
    }

    public function setGuzzleConfig(array $guzzleConfig): Config
    {
        $this->guzzleConfig = $guzzleConfig;
        return $this;
    }

    public function getAppName(): string
    {
        return $this->appName;
    }

    public function setAppName(string $appName): Config
    {
        $this->appName = $appName;
        return $this;
    }

    public function getClientUrl(): string
    {
        return $this->clientUrl;
    }

    public function setClientUrl(string $clientUrl): Config
    {
        $this->clientUrl = $clientUrl;
        return $this;
    }

    public function getHeartbeat(): int
    {
        return $this->heartbeat;
    }

    public function setHeartbeat(int $heartbeat): Config
    {
        $this->heartbeat = $heartbeat;
        return $this;
    }

    public function getExecutorServerPrefixUrl(): string
    {
        return $this->executorServerPrefixUrl;
    }

    public function setExecutorServerPrefixUrl(string $executorServerPrefixUrl): Config
    {
        $this->executorServerPrefixUrl = $executorServerPrefixUrl;
        return $this;
    }

    public function getExecutorServerPort(): int
    {
        return $this->executorServerPort;
    }

    public function setExecutorServerPort(int $executorServerPort): Config
    {
        $this->executorServerPort = $executorServerPort;
        return $this;
    }

    public function getExecutorServerHost(): string
    {
        return $this->executorServerHost;
    }

    public function setExecutorServerHost(string $executorServerHost): Config
    {
        $this->executorServerHost = $executorServerHost;
        return $this;
    }

    public function getLogRetentionDays(): int
    {
        return $this->logRetentionDays;
    }

    public function setLogRetentionDays(int $logRetentionDays): void
    {
        $this->logRetentionDays = $logRetentionDays;
    }

    public function getStartCommand(): array
    {
        return $this->startCommand;
    }

    public function setStartCommand(array $startCommand): void
    {
        $this->startCommand = $startCommand;
    }

    public function getLogFileDir(): string
    {
        return $this->logFileDir;
    }

    public function getNormalizedLogFileDir(): string
    {
        if ($this->logFileDir === '') {
            return '';
        }
        return rtrim($this->logFileDir, '/\\') . DIRECTORY_SEPARATOR;
    }

    public function setLogFileDir(string $logFileDir): void
    {
        $this->logFileDir = $logFileDir;
    }

    public function getMaxProcessLifetime(): int
    {
        return $this->maxProcessLifetime;
    }

    public function setMaxProcessLifetime(int $maxProcessLifetime): Config
    {
        $this->maxProcessLifetime = $maxProcessLifetime;
        return $this;
    }

    public function isGlueEnabled(): bool
    {
        return $this->glueEnabled;
    }

    public function setGlueEnabled(bool $glueEnabled): Config
    {
        $this->glueEnabled = $glueEnabled;
        return $this;
    }
}
