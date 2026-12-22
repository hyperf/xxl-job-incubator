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

namespace Hyperf\XxlJob\Infrastructure\Filesystem;

use Hyperf\XxlJob\Exception\XxlJobException;

/**
 * @internal
 */
class AtomicFile
{
    public static function ensureDir(string $directory): void
    {
        if (! is_dir($directory) && ! @mkdir($directory, 0755, true) && ! is_dir($directory)) {
            throw new XxlJobException(sprintf('Failed to create directory: %s.', $directory));
        }
    }

    public static function write(string $path, string $content, string $tempPrefix = '.tmp_'): void
    {
        $directory = dirname($path);
        self::ensureDir($directory);

        $temporary = tempnam($directory, $tempPrefix);
        if ($temporary === false) {
            throw new XxlJobException(sprintf('Failed to create temporary file in %s.', $directory));
        }

        try {
            if (file_put_contents($temporary, $content) !== strlen($content) || ! @rename($temporary, $path)) {
                throw new XxlJobException(sprintf('Failed to publish file: %s.', $path));
            }
        } finally {
            if (is_file($temporary)) {
                @unlink($temporary);
            }
        }
    }
}
