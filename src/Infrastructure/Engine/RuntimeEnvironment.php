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

namespace Hyperf\XxlJob\Infrastructure\Engine;

use Hyperf\Engine\Constant;
use Psr\Container\ContainerInterface;
use Swoole\Coroutine;
use Swoole\Server;
use Throwable;

use const DIRECTORY_SEPARATOR;

/**
 * @internal
 */
class RuntimeEnvironment
{
    public function __construct(protected ?ContainerInterface $container = null)
    {
    }

    public function isSwoole(): bool
    {
        return Constant::ENGINE === 'Swoole';
    }

    public function isSwow(): bool
    {
        return Constant::ENGINE === 'Swow';
    }

    public function isWindows(): bool
    {
        return '\\' === DIRECTORY_SEPARATOR;
    }

    public function hasDispatcherProcess(): bool
    {
        return $this->getClassicSwooleServer() !== null;
    }

    public function currentWorkerId(): int
    {
        $server = $this->getClassicSwooleServer();
        return $server !== null ? (int) $server->worker_id : -1;
    }

    public function supportsCoroutineCancel(): bool
    {
        if ($this->isSwow()) {
            return true;
        }
        return $this->isSwoole() && function_exists('swoole_version') && version_compare((string) swoole_version(), '6.1.0', '>=');
    }

    /**
     * @param null|callable(string): void $onError
     */
    public function cancelCoroutine(int $cid, float $timeoutSeconds = 5.0, ?callable $onError = null): bool
    {
        if ($this->isSwoole() && $this->supportsCoroutineCancel()) {
            $deadline = microtime(true) + $timeoutSeconds;
            while (Coroutine::exists($cid)) {
                try {
                    Coroutine::cancel($cid, true);
                    Coroutine::sleep(0.3);
                    if (microtime(true) >= $deadline) {
                        break;
                    }
                } catch (Throwable $throwable) {
                    if ($onError !== null) {
                        $onError($throwable->getMessage());
                    }
                }
            }
            return ! Coroutine::exists($cid);
        }

        if ($this->isSwow()) {
            \Swow\Coroutine::get($cid)?->kill();
            return true;
        }

        return false;
    }

    public function defaultExecutionMode(): string
    {
        return $this->isSwoole() ? 'process' : 'coroutine';
    }

    private function getClassicSwooleServer(): ?Server
    {
        if (! $this->isSwoole() || $this->container === null) {
            return null;
        }
        // Constant::ENGINE 在经典异步与协程风格服务下都是 'Swoole'，不能用来判断进程模型；
        // 只有经典异步服务返回 Swoole\Server，才有独立的 dispatcher 进程与 pipe
        $server = $this->container->get(Server::class);
        if ($server instanceof Server && ! Constant::isCoroutineServer($server)) {
            return $server;
        }
        return null;
    }
}
