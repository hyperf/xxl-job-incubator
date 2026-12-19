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
                // admin 缺省或显式 null 的参数不应触发未初始化属性错误，按空日志完成本次查看
                return $this->response([
                    'code' => 200,
                    'msg' => null,
                    'data' => [
                        'fromLineNum' => $logRequest->getFromLineNum(),
                        'toLineNum' => 0,
                        'logContent' => '',
                        'isEnd' => true,
                    ],
                ]);
            }

            $logContent = $this->jobExecutorLogger->retrieveLog($logRequest->getLogId(), $logRequest->getLogDateTime(), $logRequest->getFromLineNum(), -1);

            if ($logContent->getEndLine() <= 0) {
                $data = [
                    'code' => 500,
                    'msg' => 'Failed to read the log, the file does not exists',
                    'data' => [
                        'fromLineNum' => $logRequest->getFromLineNum(),
                        'toLineNum' => $logContent->getEndLine(),
                        'logContent' => '',
                        'isEnd' => true,
                    ],
                ];
                return $this->response($data);
            }

            $data = [
                'code' => 200,
                'msg' => null,
                'data' => [
                    'fromLineNum' => $logRequest->getFromLineNum(),
                    'toLineNum' => $logContent->getEndLine(),
                    'logContent' => $logContent->getContent(),
                    // The XXL-JOB Server will not rolling load the log content even isEnd returns false, so make sure all log content has been retrieved.
                    'isEnd' => true,
                ],
            ];

            return $this->response($data);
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
            $jobId = $this->parseJobId($this->input()['jobId'] ?? 0);
            $isRun = $this->jobService->isRun($jobId);
            if ($isRun) {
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
        $jobId = $this->parseJobId($this->input()['jobId'] ?? 0);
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

    protected function parseJobId(mixed $value): int
    {
        if (is_int($value) || (is_string($value) && ctype_digit($value))) {
            return (int) $value;
        }
        return 0;
    }
}
