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

namespace HyperfTest\XxlJob\Runtime;

use Hyperf\XxlJob\Config;
use Hyperf\XxlJob\Runtime\RuntimePaths;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 * @covers \Hyperf\XxlJob\Runtime\RuntimePaths
 */
class RuntimePathsTest extends TestCase
{
    public function testBuildsNormalizedPaths(): void
    {
        $dir = sys_get_temp_dir() . '/xxl_job_paths_' . uniqid('', true);
        mkdir($dir . '/logs', 0755, true);
        mkdir($dir . '/glue_scripts', 0755, true);
        try {
            $config = new Config();
            $config->setAppName('demo-app');
            $config->setLogFileDir($dir . '/logs');
            $paths = new RuntimePaths($config);

            $expectedLogDir = $dir . '/logs' . DIRECTORY_SEPARATOR;
            $expectedScriptDir = $dir . DIRECTORY_SEPARATOR . 'glue_scripts' . DIRECTORY_SEPARATOR;
            self::assertSame($expectedLogDir, $paths->logDir());
            self::assertSame($expectedLogDir . '10.log', $paths->logFile(10));
            self::assertSame($expectedLogDir . 'jobId_7.info', $paths->runInfoFile(7));
            self::assertSame($expectedLogDir . 'jobId_7.info.lock', $paths->runInfoLock(7));
            self::assertSame($expectedLogDir . 'logId_10.callback', $paths->callbackMarker(10));
            self::assertSame($expectedScriptDir, $paths->glueScriptDir());
            self::assertSame($expectedScriptDir . '7-100.sh', $paths->glueScriptFile(7, 100, '.sh'));
            self::assertSame($paths->pipeDir() . '/reply_abc', $paths->pipeReplyFile('abc'));
            self::assertSame([
                $expectedLogDir . '*.log',
                $expectedLogDir . '*.callback',
                $expectedScriptDir . '*',
            ], $paths->expirablePatterns());
        } finally {
            rmdir($dir . '/glue_scripts');
            rmdir($dir . '/logs');
            rmdir($dir);
        }
    }

    public function testEmptyLogDirReturnsEmptyPatterns(): void
    {
        $paths = new RuntimePaths(new Config());

        self::assertSame('', $paths->logDir());
        self::assertSame('', $paths->glueScriptDir());
        self::assertSame([], $paths->expirablePatterns());
    }
}
