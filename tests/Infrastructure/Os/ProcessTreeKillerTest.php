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

use Hyperf\XxlJob\Infrastructure\Engine\RuntimeEnvironment;
use Hyperf\XxlJob\Infrastructure\Os\ProcessInspector;
use Hyperf\XxlJob\Infrastructure\Os\ProcessTreeKiller;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 * @covers \Hyperf\XxlJob\Infrastructure\Os\ProcessTreeKiller
 */
class ProcessTreeKillerTest extends TestCase
{
    public function testDescendantPidsTraversesRecursivelyAndPreventsCycles(): void
    {
        $inspector = new class extends ProcessInspector {
            public function findDirectChildPids(int $ppid): array
            {
                return match ($ppid) {
                    100 => [200, 201],
                    200 => [300],
                    300 => [400],
                    400 => [100],
                    default => [],
                };
            }
        };
        $killer = new ProcessTreeKiller($inspector, new RuntimeEnvironment());

        self::assertSame(['400', '300', '201', '200'], $killer->descendantPids(100));
        self::assertSame([], $killer->descendantPids(0));
    }

    public function testKillProcessTreeRejectsInvalidPid(): void
    {
        $killer = new ProcessTreeKiller(new ProcessInspector(), new RuntimeEnvironment());

        self::assertFalse($killer->killProcessTree(null, null));
        self::assertFalse($killer->killProcessTree(null, 0));
    }
}
