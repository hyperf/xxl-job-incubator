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

namespace Hyperf\XxlJob\Dispatcher;

use Hyperf\HttpServer\Contract\ResponseInterface;
use Hyperf\XxlJob\Exception\XxlJobException;
use Hyperf\XxlJob\Glue\GlueEnum;
use Hyperf\XxlJob\Requests\LogRequest;
use Hyperf\XxlJob\Requests\RunRequest;
use Throwable;

/**
 * @internal
 */
class JobController extends BaseController
{
    public function trigger(): ResponseInterface
    {
        try {
            $runRequest = RunRequest::create($this->input());
            $message = sprintf('Received a XXL-JOB, JobId:%s LogId:%s GlueType:%s', $runRequest->getJobId(), $runRequest->getLogId(), $runRequest->getGlueType());
            if ($runRequest->getGlueType() === GlueEnum::BEAN) {
                $message .= sprintf(' ExecutorHandler:%s', $runRequest->getExecutorHandler());
            }
            $this->stdoutLogger->debug($message);

            $this->jobService->executorBlockStrategy($runRequest);
            return $this->responseSuccess();
        } catch (XxlJobException $exception) {
            $this->stdoutLogger->warning($exception->getMessage());
            return $this->responseFail($exception->getMessage());
        } catch (Throwable $throwable) {
            $this->stdoutLogger->error((string) $throwable);
            return $this->responseFail('Internal server error: ' . $throwable->getMessage());
        }
    }

    public function log(): ResponseInterface
    {
        try {
            $logRequest = LogRequest::create($this->input());
            if ($logRequest->getLogId() <= 0 || $logRequest->getLogDateTime() <= 0) {
                // admin 缺省或显式 null 的参数按空日志完成本次查看
                return $this->responseLog(200, null, $logRequest->getFromLineNum(), 0);
            }

            $logContent = $this->jobExecutorLogger->retrieveLog($logRequest->getLogId(), $logRequest->getLogDateTime(), $logRequest->getFromLineNum(), -1);
            if ($logContent->getEndLine() <= 0) {
                return $this->responseLog(500, 'Failed to read the log, the file does not exists', $logRequest->getFromLineNum(), $logContent->getEndLine());
            }

            // The XXL-JOB Server will not rolling load the log content even isEnd returns false, so make sure all log content has been retrieved.
            return $this->responseLog(200, null, $logRequest->getFromLineNum(), $logContent->getEndLine(), $logContent->getContent());
        } catch (Throwable $throwable) {
            $this->stdoutLogger->error((string) $throwable);
            return $this->responseFail($throwable->getMessage());
        }
    }

    public function beat(): ResponseInterface
    {
        return $this->responseSuccess();
    }

    public function idleBeat(): ResponseInterface
    {
        try {
            $jobId = (int) ($this->input()['jobId'] ?? 0);
            if ($this->jobService->isRun($jobId)) {
                return $this->responseFail('job thread is running or has trigger queue.');
            }
            return $this->responseSuccess();
        } catch (Throwable $throwable) {
            $this->stdoutLogger->error((string) $throwable);
            return $this->responseFail($throwable->getMessage());
        }
    }

    public function kill(): ResponseInterface
    {
        $jobId = (int) ($this->input()['jobId'] ?? 0);
        if ($jobId <= 0) {
            return $this->responseFail('The jobId must be a positive integer.');
        }
        try {
            $this->jobService->send(killJobId: $jobId);
            $this->stdoutLogger->info("XXL-JOB, kill the jobId:{$jobId} successfully");
            return $this->responseSuccess();
        } catch (Throwable $throwable) {
            $this->stdoutLogger->error($throwable);
            return $this->responseFail($throwable->getMessage());
        }
    }

    protected function responseLog(
        int $code,
        ?string $message,
        int $fromLineNum,
        int $toLineNum,
        string $logContent = '',
        bool $isEnd = true,
    ): ResponseInterface {
        return $this->response([
            'code' => $code,
            'msg' => $message,
            'data' => [
                'fromLineNum' => $fromLineNum,
                'toLineNum' => $toLineNum,
                'logContent' => $logContent,
                'isEnd' => $isEnd,
            ],
        ]);
    }
}
