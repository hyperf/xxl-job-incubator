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

use FilesystemIterator;
use Hyperf\Contract\ConfigInterface;
use Hyperf\XxlJob\Context\JobContext;
use Hyperf\XxlJob\Logger\JobExecutorFileLogger;
use Hyperf\XxlJob\Logger\JobExecutorLoggerInterface;
use Mockery as m;
use PHPUnit\Framework\TestCase;
use Psr\Log\LogLevel;

/**
 * @internal
 * @covers \Hyperf\XxlJob\Logger\JobExecutorFileLogger
 * @covers \Hyperf\XxlJob\Logger\JobLogFileObject
 */
class JobExecutorFileLoggerTest extends TestCase
{
    private string $directory;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/xxl_job_file_logger_' . uniqid('', true);
        mkdir($this->directory, 0755, true);
        JobContext::setJobLogId(null);
    }

    protected function tearDown(): void
    {
        m::close();
        JobContext::setJobLogId(null);
        if (is_dir($this->directory)) {
            foreach (new FilesystemIterator($this->directory, FilesystemIterator::SKIP_DOTS) as $file) {
                unlink($file->getPathname());
            }
            rmdir($this->directory);
        }
    }

    public function testInitNormalizesDirAndLogInterpolatesContext(): void
    {
        $logger = $this->createLogger($this->directory);
        JobContext::setJobLogId(42);

        $logger->info('Processing shard {shard} of {total}', ['shard' => 1, 'total' => 4]);

        $path = $this->directory . DIRECTORY_SEPARATOR . '42.log';
        self::assertFileExists($path);
        $content = (string) file_get_contents($path);
        self::assertStringContainsString('[INFO]: Processing shard 1 of 4', $content);
    }

    public function testLogSkipsNonPositiveLogId(): void
    {
        $logger = $this->createLogger($this->directory);
        JobContext::setJobLogId(null);

        $logger->info('should not create zero log');

        self::assertFileDoesNotExist($this->directory . DIRECTORY_SEPARATOR . '0.log');
    }

    public function testRetrieveLogReturnsZeroEndLineWhenFileMissing(): void
    {
        $logger = $this->createLogger($this->directory);

        $logContent = $logger->retrieveLog(999, 123456, 1, -1);

        self::assertSame(0, $logContent->getEndLine());
        self::assertTrue($logContent->isEnd());
    }

    public function testRetrieveLogHandlesZeroFromLineAndZeroOnlyLine(): void
    {
        $logger = $this->createLogger($this->directory);
        file_put_contents($this->directory . DIRECTORY_SEPARATOR . '88.log', "line1\n0\nline3\n");

        $logContent = $logger->retrieveLog(88, 123456, 0, -1);

        self::assertSame("line1\n0\nline3\n", $logContent->getContent());
        self::assertGreaterThanOrEqual(3, $logContent->getEndLine());
    }

    private function createLogger(string $dir): JobExecutorFileLogger
    {
        $config = m::mock(ConfigInterface::class);
        $config->shouldReceive('get')
            ->with(JobExecutorLoggerInterface::class, ['log_level' => []])
            ->andReturn(['log_level' => [LogLevel::INFO, LogLevel::WARNING, LogLevel::ERROR]]);

        $logger = new JobExecutorFileLogger($config);
        $logger->init($dir);
        return $logger;
    }
}
