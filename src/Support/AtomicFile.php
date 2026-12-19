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

namespace Hyperf\XxlJob\Support;

use Hyperf\XxlJob\Exception\XxlJobException;

class AtomicFile
{
    public static function ensureDirectory(string $directory, string $errorContext = 'XXL-JOB directory'): void
    {
        if (! is_dir($directory) && ! @mkdir($directory, 0755, true) && ! is_dir($directory)) {
            throw new XxlJobException(sprintf('Failed to create %s: %s.', $errorContext, $directory));
        }
    }

    public static function write(
        string $path,
        string $content,
        string $tempPrefix = '.tmp_',
        string $errorContext = 'XXL-JOB file',
    ): void {
        $directory = dirname($path);
        self::ensureDirectory($directory, $errorContext . ' directory');

        $temporary = tempnam($directory, $tempPrefix);
        if ($temporary === false) {
            throw new XxlJobException(sprintf('Failed to create temporary %s in %s.', $errorContext, $directory));
        }

        try {
            if (file_put_contents($temporary, $content) !== strlen($content) || ! @rename($temporary, $path)) {
                throw new XxlJobException(sprintf('Failed to publish %s: %s.', $errorContext, $path));
            }
        } finally {
            if (is_file($temporary)) {
                @unlink($temporary);
            }
        }
    }
}
