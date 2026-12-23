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
use Hyperf\Coroutine\Coroutine;
use Hyperf\Event\Contract\ListenerInterface;
use Hyperf\Process\Event\PipeMessage as UserProcessPipeMessage;
use Hyperf\XxlJob\Api\CallbackReporter;
use Hyperf\XxlJob\Delivery\JobPipeFileStore;
use Hyperf\XxlJob\Delivery\JobPipeMessage;
use Hyperf\XxlJob\Service\JobSerialExecutionService;
use Psr\Container\ContainerInterface;
use Throwable;

/**
 * @internal
 */
class OnPipeMessageListener implements ListenerInterface
{
    protected ?JobSerialExecutionService $jobSerialExecutionService = null;

    public function __construct(
        protected ContainerInterface $container,
        protected StdoutLoggerInterface $logger,
        protected JobPipeFileStore $pipeFileStore,
        protected CallbackReporter $callbackReporter,
    ) {
    }

    /**
     * @return string[] returns the events that you want to listen
     */
    public function listen(): array
    {
        return [
            UserProcessPipeMessage::class,
        ];
    }

    /**
     * Handle the Event when the event is triggered, all listeners will
     * complete before the event is returned to the EventDispatcher.
     */
    public function process(object $event): void
    {
        if ($event instanceof UserProcessPipeMessage && $event->data instanceof JobPipeMessage) {
            $cid = Coroutine::create(function () use ($event) {
                $this->handlePipeMessage($event->data);
            });
            if ($cid < 0) {
                $this->handleCoroutineCreationFailure($event->data);
            }
        }
    }

    protected function handlePipeMessage(JobPipeMessage $message): void
    {
        try {
            // 大消息在发送端落盘，这里恢复原始请求并立即清理临时文件
            $message->resolve();
            $this->jobSerialExecutionService()->handle($message->runRequest, $message->killJobId);
            if ($message->replyId !== null) {
                $this->pipeFileStore->publishReply($message->replyId, 200);
            }
        } catch (Throwable $throwable) {
            $this->logger->error($throwable->getMessage());
            if ($message->replyId !== null) {
                // kill 请求携带 replyId，HTTP worker 必须拿到真实失败而不是继续回 200
                $this->pipeFileStore->publishReply($message->replyId, 500, $throwable->getMessage());
            } elseif ($message->logId > 0) {
                // 大消息信封单独携带 logId，即使文件损坏也能告知 admin，而不是永久 running
                $this->callbackReporter->failByLogIdSafely($message->logId, $message->logDateTime, $throwable->getMessage());
            }
        }
    }

    protected function handleCoroutineCreationFailure(JobPipeMessage $message): void
    {
        $error = 'Failed to create coroutine for XXL-JOB pipe message.';
        $this->logger->error($error);
        if ($message->payloadFile !== null && is_file($message->payloadFile)) {
            @unlink($message->payloadFile);
        }
        if ($message->replyId !== null) {
            $this->pipeFileStore->publishReply($message->replyId, 500, $error);
        } elseif ($message->logId > 0) {
            $this->callbackReporter->failByLogIdSafely($message->logId, $message->logDateTime, $error);
        } elseif ($message->runRequest !== null) {
            $this->callbackReporter->failSafely($message->runRequest, $error);
        }
    }

    // Listener 在 EventDispatcher 初始化阶段会被所有进程急切实例化，按需解析避免提前拉起执行器树
    protected function jobSerialExecutionService(): JobSerialExecutionService
    {
        return $this->jobSerialExecutionService ??= $this->container->get(JobSerialExecutionService::class);
    }
}
