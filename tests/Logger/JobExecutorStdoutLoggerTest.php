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

namespace HyperfTest\XxlJob\Logger;

use Hyperf\Contract\ConfigInterface;
use Hyperf\XxlJob\Context\JobContext;
use Hyperf\XxlJob\Logger\JobExecutorLoggerInterface;
use Hyperf\XxlJob\Logger\JobExecutorStdoutLogger;
use Mockery as m;
use PHPUnit\Framework\TestCase;
use Psr\Log\LogLevel;
use stdClass;
use Symfony\Component\Console\Output\BufferedOutput;

/**
 * @internal
 * @covers \Hyperf\XxlJob\Logger\JobExecutorStdoutLogger
 */
class JobExecutorStdoutLoggerTest extends TestCase
{
    protected function tearDown(): void
    {
        m::close();
        JobContext::setJobLogId(0);
    }

    public function testInterpolatesContextWithoutTagMisalignmentAndHandlesNonStringableObjects(): void
    {
        $config = m::mock(ConfigInterface::class);
        $config->shouldReceive('get')
            ->with(JobExecutorLoggerInterface::class, ['log_level' => []])
            ->andReturn(['log_level' => [LogLevel::INFO]]);
        $output = new BufferedOutput();
        $logger = new JobExecutorStdoutLogger($config, $output);

        JobContext::setJobLogId(42);
        $logger->info('handler={handler} obj={obj} arr={arr}', [
            'component' => 'xxl-job',
            'handler' => 'demo',
            'obj' => new stdClass(),
            'arr' => ['k' => 'v'],
        ]);

        $written = $output->fetch();
        self::assertStringContainsString('[xxl-job]', $written);
        self::assertStringContainsString('XXL-JOB-LOG-ID: 42 handler=demo obj=<OBJECT> stdClass arr={"k":"v"}', $written);
    }
}
