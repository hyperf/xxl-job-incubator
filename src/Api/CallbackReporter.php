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

namespace Hyperf\XxlJob\Api;

use Hyperf\Contract\StdoutLoggerInterface;
use Hyperf\XxlJob\Requests\RunRequest;
use Throwable;

/**
 * 唯一的任务结果回调出口。
 *
 * @internal
 */
class CallbackReporter
{
    public function __construct(
        protected ApiRequest $apiRequest,
        protected StdoutLoggerInterface $stdoutLogger,
    ) {
    }

    public function success(RunRequest $request): void
    {
        $this->apiRequest->callback($request->getLogId(), $request->getLogDateTime());
    }

    public function fail(RunRequest $request, string $message): void
    {
        $this->apiRequest->callback($request->getLogId(), $request->getLogDateTime(), 500, $message);
    }

    public function failSafely(RunRequest $request, string $message): void
    {
        $this->failByLogIdSafely($request->getLogId(), $request->getLogDateTime(), $message);
    }

    public function failByLogIdSafely(int $logId, int $logDateTime, string $message): void
    {
        try {
            $this->apiRequest->callback($logId, $logDateTime, 500, $message);
        } catch (Throwable $throwable) {
            // admin 不可达只影响回调本身，不能阻断调用方或打崩协程根
            $this->stdoutLogger->error($throwable->getMessage());
        }
    }

    /**
     * @param RunRequest[] $requests
     */
    public function failMany(array $requests, string $message): void
    {
        if ($requests === []) {
            return;
        }
        $data = [];
        foreach ($requests as $request) {
            $data[] = [
                'logId' => $request->getLogId(),
                'logDateTime' => $request->getLogDateTime(),
            ];
        }
        $this->apiRequest->multipleCallback($data, 500, $message);
    }

    /**
     * @param RunRequest[] $requests
     */
    public function failManySafely(array $requests, string $message): void
    {
        try {
            $this->failMany($requests, $message);
        } catch (Throwable $throwable) {
            $this->stdoutLogger->error($throwable->getMessage());
        }
    }
}
