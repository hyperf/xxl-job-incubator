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

namespace Hyperf\XxlJob\Glue\Handlers;

use Hyperf\XxlJob\Exception\XxlJobException;
use Hyperf\XxlJob\Glue\GlueEnum;
use Hyperf\XxlJob\Requests\RunRequest;
use Symfony\Component\Process\Process;
use Throwable;

class ScriptHandler extends AbstractGlueHandler
{
    public function handle(RunRequest $request)
    {
        if (! is_dir($this->getScriptDir())) {
            mkdir($this->getScriptDir(), 0755, true);
        }
        if (! GlueEnum::isScript($request->getGlueType())) {
            return;
        }
        $this->jobExecutorCoroutine->executeCoroutine($request, function (RunRequest $request) {
            $filePath = $this->generateFilePath($request->getJobId(), $request->getGlueUpdatetime(), $request->getGlueType());
            if (! is_file($filePath)) {
                $this->writeScriptAtomically($filePath, $request->getGlueSource());
            }
            $this->executeCmd($filePath, $request);
        });
    }

    protected function generateFilePath(int $logId, int $glueUpdateTime, string $glueType): string
    {
        return $this->getScriptDir() . $logId . '-' . $glueUpdateTime . $this->getFileSuffix($glueType);
    }

    protected function getScriptDir(): string
    {
        return dirname($this->config->getLogFileDir(), 1) . '/glue_scripts/';
    }

    protected function writeScriptAtomically(string $filePath, string $content): void
    {
        $directory = dirname($filePath);
        if (! is_dir($directory) && ! @mkdir($directory, 0755, true) && ! is_dir($directory)) {
            throw new XxlJobException(sprintf('Failed to create XXL-JOB script directory: %s.', $directory));
        }
        $temporary = tempnam($directory, '.glue_');
        if ($temporary === false) {
            throw new XxlJobException(sprintf('Failed to create temporary script file in %s.', $directory));
        }
        try {
            if (file_put_contents($temporary, $content) !== strlen($content) || ! @rename($temporary, $filePath)) {
                throw new XxlJobException(sprintf('Failed to publish XXL-JOB script file: %s.', $filePath));
            }
        } finally {
            if (is_file($temporary)) {
                @unlink($temporary);
            }
        }
    }

    protected function executeCmd(string $filePath, RunRequest $request): void
    {
        $bin = $this->getCmdBin($request->getGlueType());
        $executorTimeout = $request->getExecutorTimeout();
        $process = new Process([$bin, $filePath, $request->getExecutorParams(), $request->getBroadcastIndex(), $request->getBroadcastTotal()], timeout: $executorTimeout > 0 ? $executorTimeout : null);
        try {
            $this->jobExecutorProcess->prepareJobFileInfo($request);
            $process->start();
            $request->setExtension('process', $process);
            $pid = $process->getPid();
            // 短脚本可能已快速退出，getPid() 为 null 时交给 wait() 获取真实退出状态
            if ($pid !== null && ! $this->jobExecutorProcess->updateJobFilePid($request, $pid)) {
                throw new XxlJobException('The script job has been superseded by a new logId before its pid was published.');
            }
            $process->wait(function ($type, $buffer): void {
                $buffer = trim($buffer);
                if ($type === Process::ERR) {
                    $this->jobExecutorLogger->error($buffer);
                } else {
                    $this->jobExecutorLogger->info($buffer);
                }
            });
            if (! $process->isSuccessful()) {
                $message = trim($process->getErrorOutput());
                throw new XxlJobException($message !== '' ? $message : sprintf('Script exited with code %s.', $process->getExitCode() ?? 'unknown'));
            }
        } catch (Throwable $throwable) {
            try {
                // info 发布失败时子进程可能仍在运行，必须先回收再把异常交给上层补 500
                if ($process->isRunning()) {
                    $process->stop(1);
                }
            } catch (Throwable $stopError) {
                $this->stdoutLogger->error($stopError->getMessage());
            }
            throw $throwable;
        } finally {
            // JobRunContent 由外层 AbstractJobExecutor::execute() 在回调完成后、AfterJobRun 之前统一清理
            $this->jobExecutorProcess->removeJobFileInfo($request->getJobId(), $request->getLogId());
        }
    }

    protected function getCmdBin(string $type): string
    {
        return GlueEnum::getCmd($type);
    }

    protected function getFileSuffix(string $type): string
    {
        return GlueEnum::getSuffix($type);
    }
}
