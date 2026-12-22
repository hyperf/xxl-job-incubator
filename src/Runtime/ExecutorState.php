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

/**
 * @internal
 */
final class ExecutorState
{
    private bool $httpServiceReady = true;

    private string $clientUrl = '';

    public function markHttpServiceUnavailable(): void
    {
        $this->httpServiceReady = false;
    }

    public function isHttpServiceReady(): bool
    {
        return $this->httpServiceReady;
    }

    public function setClientUrl(string $url): void
    {
        $this->clientUrl = $url;
    }

    public function getClientUrl(): string
    {
        return $this->clientUrl;
    }

    public function isEnabled(Config $config): bool
    {
        return $config->isEnable() && $this->httpServiceReady;
    }

    public function resolveClientUrl(Config $config): string
    {
        return $this->clientUrl !== '' ? $this->clientUrl : $config->getClientUrl();
    }
}
