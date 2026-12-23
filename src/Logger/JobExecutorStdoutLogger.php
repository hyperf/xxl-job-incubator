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

namespace Hyperf\XxlJob\Logger;

use Hyperf\XxlJob\Context\JobContext;
use Stringable;

class JobExecutorStdoutLogger extends AbstractLogger implements JobExecutorLoggerInterface
{
    public function log($level, $message, array $context = []): void
    {
        if (! JobContext::hasJobLogId()) {
            return;
        }
        $config = $this->config->get(JobExecutorLoggerInterface::class, ['log_level' => []]);
        if (! in_array($level, $config['log_level'], true)) {
            return;
        }
        $jobIdMessage = 'XXL-JOB-LOG-ID: ' . JobContext::getJobLogId() . ' ';
        $message = $jobIdMessage . $message;

        $tags = array_intersect_key($context, array_flip($this->tags));
        $context = array_diff_key($context, $tags);

        foreach ($context as $key => $value) {
            if (is_object($value) && ! $value instanceof Stringable) {
                $context[$key] = '<OBJECT> ' . $value::class;
            } elseif (is_array($value)) {
                $context[$key] = json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '<ARRAY>';
            }
        }

        $search = array_map(static fn ($key) => sprintf('{%s}', $key), array_keys($context));
        $message = str_replace($search, array_values($context), $this->getMessage((string) $message, $level, $tags));

        $this->output->writeln($message);
    }

    public function retrieveLog(int $logId, int $logDateTime, int $fromLineNum, int $lineLimit): LogContent
    {
        return new LogContent(sprintf('%s does not supports retrieve log', static::class), 0, true);
    }
}
