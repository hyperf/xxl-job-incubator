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

namespace Hyperf\XxlJob\Service;

use Hyperf\Engine\Channel;
use Hyperf\XxlJob\Requests\RunRequest;

/**
 * 按 jobId 管理的串行任务队列与代际标记。
 *
 * @internal
 */
final class SerialQueue
{
    private const CAPACITY = 1000;

    /**
     * @var array<int, Channel>
     */
    private array $channels = [];

    /**
     * @var array<int, bool>
     */
    private array $started = [];

    public function push(int $jobId, RunRequest $request, float $timeout = 5.0): bool
    {
        $this->channels[$jobId] ??= new Channel(self::CAPACITY);
        return (bool) $this->channels[$jobId]->push($request, $timeout);
    }

    public function channel(int $jobId): ?Channel
    {
        return $this->channels[$jobId] ?? null;
    }

    public function setChannel(int $jobId, Channel $channel): void
    {
        $this->channels[$jobId] = $channel;
    }

    public function isStarted(int $jobId): bool
    {
        return $this->started[$jobId] ?? false;
    }

    public function markStarted(int $jobId): void
    {
        $this->started[$jobId] = true;
    }

    public function isCurrent(int $jobId, Channel $channel): bool
    {
        return ($this->channels[$jobId] ?? null) === $channel;
    }

    public function remove(int $jobId, ?Channel $channel = null): void
    {
        // loop 收尾会带上本代 Channel；身份不一致说明 kill 后已重建，旧 loop 不能删新状态
        if ($channel !== null && ! $this->isCurrent($jobId, $channel)) {
            return;
        }
        unset($this->channels[$jobId], $this->started[$jobId]);
    }

    /**
     * @return RunRequest[]
     */
    public function drain(int $jobId): array
    {
        $channel = $this->channels[$jobId] ?? null;
        if (! $channel) {
            return [];
        }
        return $this->drainChannel($channel);
    }

    /**
     * 取出当前代全部排队请求并立即摘除通道，避免排空让出协程期间新调度落入旧代。
     *
     * @return RunRequest[]
     */
    public function drainAndRemove(int $jobId): array
    {
        $channel = $this->channels[$jobId] ?? null;
        $this->remove($jobId);
        if (! $channel) {
            return [];
        }
        return $this->drainChannel($channel);
    }

    /**
     * @return RunRequest[]
     */
    public function drainAll(): array
    {
        $requests = [];
        foreach ($this->channels as $channel) {
            foreach ($this->drainChannel($channel) as $request) {
                $requests[] = $request;
            }
        }
        $this->channels = [];
        $this->started = [];
        return $requests;
    }

    public function hasPending(): bool
    {
        foreach ($this->channels as $channel) {
            if ($channel->length() > 0) {
                return true;
            }
        }
        return false;
    }

    public function isEmpty(): bool
    {
        return $this->channels === [];
    }

    /**
     * @return RunRequest[]
     */
    private function drainChannel(Channel $channel): array
    {
        $requests = [];
        while (! $channel->isEmpty()) {
            // isEmpty 与 pop 之间 loop 可能抢走最后一条消息；false 不是可回调的 RunRequest
            $request = $channel->pop(0.01);
            if (! $request instanceof RunRequest) {
                break;
            }
            $requests[] = $request;
        }
        return $requests;
    }
}
