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

namespace Hyperf\XxlJob\Delivery;

use Hyperf\Coroutine\Coroutine;
use Hyperf\Process\ProcessCollector;
use Hyperf\XxlJob\Api\CallbackReporter;
use Hyperf\XxlJob\Exception\GlueHandlerExecutionException;
use Hyperf\XxlJob\Process\JobDispatcherProcess;
use Throwable;

/**
 * worker → dispatcher 投递客户端。
 *
 * @internal
 */
class DispatcherClient
{
    public function __construct(
        protected JobPipeFileStore $pipeFileStore,
        protected CallbackReporter $callbackReporter,
    ) {
    }

    /**
     * 小消息直接走 pipe；超过接收上限的 GLUE 源码先完整落盘，避免 datagram 静默截断。
     */
    public function send(JobPipeMessage $message): void
    {
        $this->sendToDispatcher($message);
        if ($message->replyId !== null) {
            $this->waitForKillReply($message->replyId);
        }
    }

    protected function sendToDispatcher(JobPipeMessage $message): void
    {
        $payloadFile = null;
        try {
            $process = ProcessCollector::get(JobDispatcherProcess::JOB_DISPATCHER_NAME)[0] ?? null;
            if (! $process) {
                throw new GlueHandlerExecutionException('XXL-JOB dispatcher process is unavailable.');
            }
            $exportSocket = $process->exportSocket();
            if ($exportSocket === false) {
                throw new GlueHandlerExecutionException('XXL-JOB dispatcher socket is unavailable.');
            }

            $payload = $this->serializePipeMessage($message, $payloadFile);
            $sent = $exportSocket->send($payload, 10);
            if ($sent === false || $sent !== strlen($payload)) {
                throw new GlueHandlerExecutionException('XXL-JOB dispatcher pipe send failed or wrote a partial message.');
            }
            // 大消息发送成功后，临时文件交由接收端 resolve() 消费并删除
        } catch (Throwable $throwable) {
            if ($payloadFile !== null) {
                @unlink($payloadFile);
            }
            if ($message->runRequest !== null) {
                // 投递失败必须同时通过 HTTP 与 callback 告知 admin，避免日志永久停在 running
                $this->callbackReporter->failSafely($message->runRequest, $throwable->getMessage());
            }
            if ($throwable instanceof GlueHandlerExecutionException) {
                throw $throwable;
            }
            throw new GlueHandlerExecutionException($throwable->getMessage(), 0, $throwable);
        }
    }

    protected function waitForKillReply(string $replyId): void
    {
        $deadline = microtime(true) + 10;
        while (microtime(true) < $deadline) {
            $reply = $this->pipeFileStore->consumeReply($replyId);
            if ($reply !== null) {
                if ($reply['code'] !== 200) {
                    throw new GlueHandlerExecutionException($reply['msg'] !== '' ? $reply['msg'] : 'XXL-JOB kill failed.');
                }
                return;
            }
            Coroutine::sleep(0.01);
        }
        throw new GlueHandlerExecutionException('Timed out waiting for XXL-JOB kill acknowledgement.');
    }

    protected function serializePipeMessage(JobPipeMessage $message, ?string &$payloadFile): string
    {
        $payload = serialize($message);
        if (strlen($payload) <= JobDispatcherProcess::RECV_LENGTH) {
            return $payload;
        }

        $path = $this->pipeFileStore->putPayload($payload);
        $payloadFile = $path;

        return serialize(new JobPipeMessage(
            killJobId: $message->killJobId,
            fromWorkerId: $message->fromWorkerId,
            payloadFile: $path,
            replyId: $message->replyId,
            logId: $message->logId,
            logDateTime: $message->logDateTime,
        ));
    }
}
