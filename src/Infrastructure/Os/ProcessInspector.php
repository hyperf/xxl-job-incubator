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

namespace Hyperf\XxlJob\Infrastructure\Os;

/**
 * @internal
 */
class ProcessInspector
{
    public function readStartTime(?int $pid): ?int
    {
        if ($pid === null || $pid <= 0) {
            return null;
        }
        $fields = $this->readStatFields('/proc/' . $pid . '/stat');
        if ($fields === null || ($fields[0] ?? null) === 'Z') {
            return null;
        }
        // /proc/[pid]/stat 右括号后依次为 state(0)...starttime(19)
        return isset($fields[19]) && is_numeric($fields[19]) ? (int) $fields[19] : null;
    }

    /**
     * @return int[]
     */
    public function findDirectChildPids(int $ppid): array
    {
        if ($ppid <= 0) {
            return [];
        }
        // Linux 优先直接扫描 /proc，避免精简 Alpine 容器缺少 pgrep 时漏杀子进程
        if (is_dir('/proc') && is_readable('/proc')) {
            $children = [];
            foreach (glob('/proc/[0-9]*/stat') ?: [] as $statFile) {
                $fields = $this->readStatFields($statFile);
                if ($fields !== null && isset($fields[1]) && is_numeric($fields[1]) && (int) $fields[1] === $ppid) {
                    $pid = (int) basename(dirname($statFile));
                    if ($pid > 0) {
                        $children[] = $pid;
                    }
                }
            }
            return $children;
        }

        $pids = trim((string) shell_exec(sprintf('pgrep -P %d 2>/dev/null', $ppid)));
        if ($pids === '') {
            return [];
        }
        $children = [];
        foreach (preg_split('/\s+/', $pids) ?: [] as $pid) {
            if (ctype_digit($pid) && (int) $pid > 0) {
                $children[] = (int) $pid;
            }
        }
        return $children;
    }

    /**
     * 解析 /proc/[pid]/stat 中最后一个右括号后的字段数组（comm 可能包含空格与括号）。
     *
     * @return null|string[]
     */
    protected function readStatFields(string $statFile): ?array
    {
        if (! is_file($statFile)) {
            return null;
        }
        $stat = @file_get_contents($statFile);
        if ($stat === false) {
            return null;
        }
        $closing = strrpos($stat, ')');
        if ($closing === false) {
            return null;
        }
        return explode(' ', trim(substr($stat, $closing + 2)));
    }
}
