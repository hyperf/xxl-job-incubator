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
use Hyperf\XxlJob\Runtime\ExecutorState;
use Throwable;

/**
 * @internal
 */
class OnShutdownListener implements ListenerInterface
{
    protected bool $processed = false;

    public function __construct(
        protected StdoutLoggerInterface $logger,
        protected Config $xxlConfig,
        protected ApiRequest $apiRequest,
        protected ExecutorState $executorState,
    ) {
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

        if (! $this->executorState->isEnabled($this->xxlConfig)) {
            return;
        }
        $appName = $this->xxlConfig->getAppName();
        $clientUrl = $this->executorState->resolveClientUrl($this->xxlConfig);
        try {
            $this->apiRequest->registryRemove($appName, $clientUrl);
            $this->logger->info(sprintf('Remove the XXL-JOB app name: %s url:%s is successful', $appName, $clientUrl));
        } catch (Throwable $throwable) {
            $this->logger->error(sprintf(
                'Failed to remove the XXL-JOB app name:%s url:%s with message: %s',
                $appName,
                $clientUrl,
                $throwable->getMessage()
            ));
        }
    }
}
