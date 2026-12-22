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

use Hyperf\XxlJob\Requests\RunRequest;
use Hyperf\XxlJob\Runtime\RunningJobRegistry;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 * @covers \Hyperf\XxlJob\Runtime\JobRun
 * @covers \Hyperf\XxlJob\Runtime\RunningJobRegistry
 */
class RunningJobRegistryTest extends TestCase
{
    private RunningJobRegistry $registry;

    protected function setUp(): void
    {
        $this->registry = new RunningJobRegistry();
    }

    public function testPutAndGetJobRun(): void
    {
        $req = $this->createRunRequest(42, 999);
        $jobRun = $this->registry->put($req);

        self::assertSame($jobRun, $this->registry->get(42));
        self::assertSame($req, $this->registry->get(42)?->request);
        self::assertFalse($jobRun->isKillReported());
        $jobRun->markKillReported();
        self::assertTrue($jobRun->isKillReported());
        $jobRun->resetKillReported();
        self::assertFalse($jobRun->isKillReported());
    }

    public function testGetReturnsNullForUnknownJob(): void
    {
        self::assertNull($this->registry->get(99999));
    }

    public function testHasAndRemove(): void
    {
        self::assertFalse($this->registry->has(1));
        $this->registry->put($this->createRunRequest(1, 100));
        self::assertTrue($this->registry->has(1));

        $this->registry->remove(1, 100);
        self::assertFalse($this->registry->has(1));
        self::assertNull($this->registry->get(1));
    }

    public function testRunningJobIds(): void
    {
        self::assertSame([], $this->registry->runningJobIds());

        $this->registry->put($this->createRunRequest(1, 101));
        $this->registry->put($this->createRunRequest(2, 102));
        $this->registry->put($this->createRunRequest(3, 103));

        $running = $this->registry->runningJobIds();
        sort($running);
        self::assertSame([1, 2, 3], $running);
    }

    public function testMultipleJobsIndependent(): void
    {
        $this->registry->put($this->createRunRequest(1, 101));
        $req2 = $this->createRunRequest(2, 102);
        $this->registry->put($req2);

        $this->registry->remove(1, 101);

        self::assertFalse($this->registry->has(1));
        self::assertTrue($this->registry->has(2));
        self::assertSame($req2, $this->registry->get(2)?->request);
    }

    public function testWaitReturnsCompleteWhenRegistrationWasAlreadyRemoved(): void
    {
        self::assertTrue($this->registry->wait(999, 1));
    }

    public function testStaleLogIdCannotRemoveNewGeneration(): void
    {
        $oldRequest = $this->createRunRequest(1, 100);
        $newRequest = $this->createRunRequest(1, 200);
        $this->registry->put($oldRequest);
        $this->registry->put($newRequest);

        // 旧任务收尾只能唤醒自己的 Coordinator，不能删掉同 jobId 的新登记
        $this->registry->remove(1, 100);
        self::assertSame($newRequest, $this->registry->get(1)?->request);

        $this->registry->remove(1, 200);
        self::assertFalse($this->registry->has(1));
    }

    private function createRunRequest(int $jobId = 1, int $logId = 100): RunRequest
    {
        return RunRequest::create([
            'jobId' => $jobId,
            'logId' => $logId,
        ]);
    }
}
