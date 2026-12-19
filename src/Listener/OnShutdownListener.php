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

use Hyperf\Contract\StdoutLoggerInterface;
use Hyperf\Event\Contract\ListenerInterface;
use Hyperf\Framework\Event\OnShutdown;
use Hyperf\Server\Event\CoroutineServerStop;
use Hyperf\XxlJob\Api\ApiRequest;
use Hyperf\XxlJob\Config;
use Psr\Container\ContainerInterface;
use Psr\Http\Message\ResponseInterface;
use Throwable;

class OnShutdownListener implements ListenerInterface
{
    protected ContainerInterface $container;

    protected StdoutLoggerInterface $logger;

    protected bool $processed = false;

    protected Config $xxlConfig;

    public function __construct(ContainerInterface $container)
    {
        $this->container = $container;
        $this->logger = $container->get(StdoutLoggerInterface::class);
        $this->xxlConfig = $container->get(Config::class);
    }

    public function listen(): array
    {
        return [
            OnShutdown::class,
            CoroutineServerStop::class,
        ];
    }

    public function process(object $event): void
    {
        if ($this->processed) {
            return;
        }
        $this->processed = true;

        if (! $this->xxlConfig->isEnable()) {
            return;
        }
        try {
            $response = $this->container->get(ApiRequest::class)->registryRemove($this->xxlConfig->getAppName(), $this->xxlConfig->getClientUrl());
            if ($this->isRemoveSuccess($response)) {
                $this->logger->info(sprintf('Remove the XXL-JOB app name: %s url:%s is successful', $this->xxlConfig->getAppName(), $this->xxlConfig->getClientUrl()));
            } else {
                $this->logger->error(sprintf('Failed to remove the XXL-JOB app name:%s url:%s', $this->xxlConfig->getAppName(), $this->xxlConfig->getClientUrl()));
            }
        } catch (Throwable $throwable) {
            $this->logger->error(sprintf(
                'Failed to remove the XXL-JOB app name:%s url:%s with message: %s',
                $this->xxlConfig->getAppName(),
                $this->xxlConfig->getClientUrl(),
                $throwable->getMessage()
            ));
        }
    }

    protected function isRemoveSuccess(ResponseInterface $response): bool
    {
        if ($response->getStatusCode() !== 200) {
            return false;
        }
        $content = trim((string) $response->getBody());
        if ($content === '') {
            return false;
        }
        $result = json_decode($content, true);
        return is_array($result) && (int) ($result['code'] ?? 0) === 200;
    }
}
