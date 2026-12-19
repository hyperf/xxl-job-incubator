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

namespace HyperfTest\XxlJob\Support;

use Hyperf\XxlJob\Support\ProcessInspector;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 * @covers \Hyperf\XxlJob\Support\ProcessInspector
 */
class ProcessInspectorTest extends TestCase
{
    public function testInvalidPidReturnsEmptyOrNull(): void
    {
        self::assertNull(ProcessInspector::readStartTime(null));
        self::assertNull(ProcessInspector::readStartTime(0));
        self::assertNull(ProcessInspector::readStartTime(-1));
        self::assertSame([], ProcessInspector::findDirectChildPids(0));
        self::assertSame([], ProcessInspector::findDirectChildPids(-1));
    }

    public function testReadStartTimeForCurrentProcessOnLinux(): void
    {
        if (! is_dir('/proc')) {
            $this->markTestSkipped('/proc is unavailable on this OS.');
        }

        $pid = getmypid();
        self::assertIsInt($pid);
        self::assertIsInt(ProcessInspector::readStartTime($pid));
    }
}
