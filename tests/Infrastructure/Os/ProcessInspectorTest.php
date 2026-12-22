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

namespace HyperfTest\XxlJob\Infrastructure\Os;

use Hyperf\XxlJob\Infrastructure\Os\ProcessInspector;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 * @covers \Hyperf\XxlJob\Infrastructure\Os\ProcessInspector
 */
class ProcessInspectorTest extends TestCase
{
    public function testInvalidPidReturnsEmptyOrNull(): void
    {
        $inspector = new ProcessInspector();

        self::assertNull($inspector->readStartTime(null));
        self::assertNull($inspector->readStartTime(0));
        self::assertNull($inspector->readStartTime(-1));
        self::assertSame([], $inspector->findDirectChildPids(0));
        self::assertSame([], $inspector->findDirectChildPids(-1));
    }

    public function testReadStartTimeForCurrentProcessOnLinux(): void
    {
        if (! is_dir('/proc')) {
            $this->markTestSkipped('/proc is unavailable on this OS.');
        }

        $pid = getmypid();
        self::assertIsInt($pid);
        self::assertIsInt((new ProcessInspector())->readStartTime($pid));
    }
}
