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

namespace HyperfTest\XxlJob\Infrastructure\Filesystem;

use Hyperf\XxlJob\Exception\XxlJobException;
use Hyperf\XxlJob\Infrastructure\Filesystem\AtomicFile;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 * @covers \Hyperf\XxlJob\Infrastructure\Filesystem\AtomicFile
 */
class AtomicFileTest extends TestCase
{
    private string $directory;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/xxl_job_atomic_' . uniqid('', true);
    }

    protected function tearDown(): void
    {
        $remove = function (string $path) use (&$remove): void {
            if (is_file($path)) {
                unlink($path);
                return;
            }
            if (! is_dir($path)) {
                return;
            }
            foreach (array_diff(scandir($path) ?: [], ['.', '..']) as $item) {
                $remove($path . DIRECTORY_SEPARATOR . $item);
            }
            rmdir($path);
        };
        $remove($this->directory);
    }

    public function testWriteCreatesDirectoryAndPublishesAtomically(): void
    {
        $path = $this->directory . '/nested/data.json';

        AtomicFile::write($path, '{"ok":true}', '.test_');

        self::assertFileExists($path);
        self::assertSame('{"ok":true}', file_get_contents($path));
        self::assertSame([], glob(dirname($path) . '/.test_*') ?: []);
    }

    public function testEnsureDirThrowsWhenBlockedByFile(): void
    {
        mkdir($this->directory, 0755, true);
        $file = $this->directory . '/blocking';
        file_put_contents($file, 'x');
        $target = $file . '/sub';

        $this->expectException(XxlJobException::class);
        $this->expectExceptionMessage('Failed to create directory: ' . $target);
        AtomicFile::ensureDir($target);
    }
}
