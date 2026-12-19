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

namespace HyperfTest\XxlJob;

use Hyperf\Contract\ConfigInterface;
use Hyperf\Contract\StdoutLoggerInterface;
use Hyperf\XxlJob\Config;
use Hyperf\XxlJob\ConfigFactory;
use Hyperf\XxlJob\Exception\XxlJobException;
use Mockery as m;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;

/**
 * @internal
 * @covers \Hyperf\XxlJob\ConfigFactory
 */
class ConfigFactoryTest extends TestCase
{
    protected function tearDown(): void
    {
        m::close();
    }

    public function testInvokeCreatesConfigWithDefaults(): void
    {
        $hyperfConfig = m::mock(ConfigInterface::class);
        $hyperfConfig->shouldReceive('get')->with('xxl_job.enable')->andReturn(null);
        $hyperfConfig->shouldReceive('get')->with('xxl_job.app_name')->andReturn(null);
        $hyperfConfig->shouldReceive('get')->with('xxl_job.access_token')->andReturn(null);
        $hyperfConfig->shouldReceive('get')->with('xxl_job.glue_enabled')->andReturn(null);
        $hyperfConfig->shouldReceive('get')->with('xxl_job.admin_address')->andReturn('http://127.0.0.1:8080/xxl-job-admin');
        $hyperfConfig->shouldReceive('get')->with('xxl_job.heartbeat')->andReturn(null);
        $hyperfConfig->shouldReceive('get')->with('xxl_job.executor_server.host')->andReturn(null);
        $hyperfConfig->shouldReceive('get')->with('xxl_job.executor_server.port')->andReturn(null);
        $hyperfConfig->shouldReceive('get')->with('xxl_job.executor_server.prefix_url')->andReturn(null);
        $hyperfConfig->shouldReceive('get')->with('xxl_job.execution_mode')->andReturn(null);
        $hyperfConfig->shouldReceive('has')->with('xxl_job.guzzle_config')->andReturn(false);
        $hyperfConfig->shouldReceive('has')->with('xxl_job.guzzle.config')->andReturn(false);
        $hyperfConfig->shouldReceive('get')->with('xxl_job.log_retention_days')->andReturn(null);
        $hyperfConfig->shouldReceive('get')->with('xxl_job.max_process_lifetime')->andReturn(null);
        $hyperfConfig->shouldReceive('get')->with('xxl_job.start_command')->andReturn(null);
        $hyperfConfig->shouldReceive('get')->with('xxl_job.file_logger.dir')->andReturn(null);

        $stdoutLogger = m::mock(StdoutLoggerInterface::class);
        $stdoutLogger->shouldReceive('debug')
            ->once()
            ->with('xxl_job.access_token is not configured. All executor requests will be rejected.');

        $container = m::mock(ContainerInterface::class);
        $container->shouldReceive('get')->with(ConfigInterface::class)->andReturn($hyperfConfig);
        $container->shouldReceive('get')->with(StdoutLoggerInterface::class)->andReturn($stdoutLogger);

        $factory = new ConfigFactory();
        /** @var Config $config */
        $config = $factory($container);

        $this->assertInstanceOf(Config::class, $config);
        $this->assertFalse($config->isEnable());
        $this->assertSame('', $config->getAppName());
        $this->assertSame('http://127.0.0.1:8080', $config->getBaseUri());
        $this->assertSame('/xxl-job-admin', $config->getServerUrlPath());
        $this->assertSame(30, $config->getHeartbeat());
        $this->assertSame(9501, $config->getExecutorServerPort());
        $this->assertSame(-1, $config->getLogRetentionDays());
        $this->assertTrue($config->isGlueEnabled());
    }

    public function testInvokeWithCustomValues(): void
    {
        $hyperfConfig = m::mock(ConfigInterface::class);
        $hyperfConfig->shouldReceive('get')->with('xxl_job.enable')->andReturn(true);
        $hyperfConfig->shouldReceive('get')->with('xxl_job.app_name')->andReturn('my-app');
        $hyperfConfig->shouldReceive('get')->with('xxl_job.access_token')->andReturn('tok123');
        $hyperfConfig->shouldReceive('get')->with('xxl_job.glue_enabled')->andReturn('false');
        $hyperfConfig->shouldReceive('get')->with('xxl_job.admin_address')->andReturn('http://admin.example.com:9090/admin-path');
        $hyperfConfig->shouldReceive('get')->with('xxl_job.heartbeat')->andReturn(60);
        $hyperfConfig->shouldReceive('get')->with('xxl_job.executor_server.host')->andReturn('10.0.0.1');
        $hyperfConfig->shouldReceive('get')->with('xxl_job.executor_server.port')->andReturn(8080);
        $hyperfConfig->shouldReceive('get')->with('xxl_job.executor_server.prefix_url')->andReturn('my-executor');
        $hyperfConfig->shouldReceive('get')->with('xxl_job.execution_mode')->andReturn('process');
        $hyperfConfig->shouldReceive('has')->with('xxl_job.guzzle_config')->andReturn(false);
        $hyperfConfig->shouldReceive('has')->with('xxl_job.guzzle.config')->andReturn(false);
        $hyperfConfig->shouldReceive('get')->with('xxl_job.log_retention_days')->andReturn(7);
        $hyperfConfig->shouldReceive('get')->with('xxl_job.max_process_lifetime')->andReturn(86400);
        $hyperfConfig->shouldReceive('get')->with('xxl_job.start_command')->andReturn(null);
        $hyperfConfig->shouldReceive('get')->with('xxl_job.file_logger.dir')->andReturn(null);

        $container = m::mock(ContainerInterface::class);
        $container->shouldReceive('get')->with(ConfigInterface::class)->andReturn($hyperfConfig);

        $factory = new ConfigFactory();
        /** @var Config $config */
        $config = $factory($container);

        $this->assertTrue($config->isEnable());
        $this->assertSame('my-app', $config->getAppName());
        $this->assertSame('tok123', $config->getAccessToken());
        $this->assertSame('http://admin.example.com:9090', $config->getBaseUri());
        $this->assertSame('/admin-path', $config->getServerUrlPath());
        $this->assertSame(60, $config->getHeartbeat());
        $this->assertSame('10.0.0.1', $config->getExecutorServerHost());
        $this->assertSame(8080, $config->getExecutorServerPort());
        $this->assertSame('my-executor', $config->getExecutorServerPrefixUrl());
        $this->assertSame('process', $config->getExecutionMode());
        $this->assertSame(7, $config->getLogRetentionDays());
        $this->assertSame(86400, $config->getMaxProcessLifetime());
        $this->assertFalse($config->isGlueEnabled());
    }

    public function testInvokeWithGuzzleConfig(): void
    {
        $hyperfConfig = m::mock(ConfigInterface::class);
        $hyperfConfig->shouldReceive('get')->with('xxl_job.enable')->andReturn(null);
        $hyperfConfig->shouldReceive('get')->with('xxl_job.app_name')->andReturn(null);
        $hyperfConfig->shouldReceive('get')->with('xxl_job.access_token')->andReturn(null);
        $hyperfConfig->shouldReceive('get')->with('xxl_job.glue_enabled')->andReturn(null);
        $hyperfConfig->shouldReceive('get')->with('xxl_job.admin_address')->andReturn('http://127.0.0.1:8080/xxl-job-admin');
        $hyperfConfig->shouldReceive('get')->with('xxl_job.heartbeat')->andReturn(null);
        $hyperfConfig->shouldReceive('get')->with('xxl_job.executor_server.host')->andReturn(null);
        $hyperfConfig->shouldReceive('get')->with('xxl_job.executor_server.port')->andReturn(null);
        $hyperfConfig->shouldReceive('get')->with('xxl_job.executor_server.prefix_url')->andReturn(null);
        $hyperfConfig->shouldReceive('get')->with('xxl_job.execution_mode')->andReturn(null);
        $hyperfConfig->shouldReceive('has')->with('xxl_job.guzzle_config')->andReturn(false);
        $hyperfConfig->shouldReceive('has')->with('xxl_job.guzzle.config')->andReturn(true);
        $hyperfConfig->shouldReceive('get')->with('xxl_job.guzzle.config')->andReturn(['timeout' => 99, 'headers' => ['X-Custom' => 'Val']]);
        $hyperfConfig->shouldReceive('get')->with('xxl_job.log_retention_days')->andReturn(null);
        $hyperfConfig->shouldReceive('get')->with('xxl_job.max_process_lifetime')->andReturn(null);
        $hyperfConfig->shouldReceive('get')->with('xxl_job.start_command')->andReturn(null);
        $hyperfConfig->shouldReceive('get')->with('xxl_job.file_logger.dir')->andReturn(null);

        $stdoutLogger = m::mock(StdoutLoggerInterface::class);
        $stdoutLogger->shouldReceive('debug')
            ->once()
            ->with('xxl_job.access_token is not configured. All executor requests will be rejected.');

        $container = m::mock(ContainerInterface::class);
        $container->shouldReceive('get')->with(ConfigInterface::class)->andReturn($hyperfConfig);
        $container->shouldReceive('get')->with(StdoutLoggerInterface::class)->andReturn($stdoutLogger);

        $factory = new ConfigFactory();
        /** @var Config $config */
        $config = $factory($container);

        $guzzle = $config->getGuzzleConfig();
        $this->assertSame(99, $guzzle['timeout']);
        $this->assertSame('Val', $guzzle['headers']['X-Custom']);
    }

    public function testInvokeNormalizesEnvStringValues(): void
    {
        $container = $this->createContainer([
            'xxl_job.enable' => '1',
            'xxl_job.access_token' => 'tok123',
            'xxl_job.admin_address' => 'http://127.0.0.1:8080/xxl-job-admin',
            'xxl_job.heartbeat' => '60',
            'xxl_job.log_retention_days' => '7',
        ]);

        $config = (new ConfigFactory())($container);

        $this->assertTrue($config->isEnable());
        $this->assertSame(60, $config->getHeartbeat());
        $this->assertSame(7, $config->getLogRetentionDays());
    }

    public function testInvokeNormalizesAdminAddressTrailingSlash(): void
    {
        $container = $this->createContainer([
            'xxl_job.access_token' => 'tok123',
            'xxl_job.admin_address' => 'http://10.0.0.5:8080/',
        ]);

        $config = (new ConfigFactory())($container);

        $this->assertSame('http://10.0.0.5:8080', $config->getBaseUri());
        $this->assertSame('', $config->getServerUrlPath());
    }

    public function testInvokeRejectsAdminAddressWithoutSchemeWhenEnabled(): void
    {
        $container = $this->createContainer([
            'xxl_job.enable' => true,
            'xxl_job.access_token' => 'tok123',
            'xxl_job.admin_address' => '192.168.1.197:8083/xxl-job-admin',
        ]);

        $this->expectException(\InvalidArgumentException::class);
        (new ConfigFactory())($container);
    }

    public function testInvokeToleratesInvalidAdminAddressWhenDisabled(): void
    {
        $container = $this->createContainer([
            'xxl_job.enable' => false,
            'xxl_job.access_token' => 'tok123',
            'xxl_job.admin_address' => '192.168.1.197:8083/xxl-job-admin',
        ]);

        $config = (new ConfigFactory())($container);

        $this->assertFalse($config->isEnable());
        $this->assertSame('http://127.0.0.1:8080', $config->getBaseUri());
        $this->assertSame('/xxl-job-admin', $config->getServerUrlPath());
    }

    public function testInvokeWithPublishedGuzzleConfigKey(): void
    {
        $hyperfConfig = m::mock(ConfigInterface::class);
        $hyperfConfig->shouldReceive('get')->andReturnUsing(static fn (string $key, $default = null) => match ($key) {
            'xxl_job.access_token' => 'tok123',
            'xxl_job.admin_address' => 'http://127.0.0.1:8080',
            'xxl_job.guzzle_config' => ['timeout' => 45, 'headers' => ['X-Pub' => 'Yes']],
            default => $default,
        });
        $hyperfConfig->shouldReceive('has')->with('xxl_job.guzzle_config')->andReturn(true);

        $container = m::mock(ContainerInterface::class);
        $container->shouldReceive('get')->with(ConfigInterface::class)->andReturn($hyperfConfig);

        $config = (new ConfigFactory())($container);

        $this->assertSame(45, $config->getGuzzleConfig()['timeout']);
        $this->assertSame('Yes', $config->getGuzzleConfig()['headers']['X-Pub']);
    }

    public function testInvokeNormalizesLogFileDirTrailingSlash(): void
    {
        $dir = sys_get_temp_dir() . '/xxl_job_cfg_' . uniqid('', true);
        try {
            $container = $this->createContainer([
                'xxl_job.enable' => true,
                'xxl_job.access_token' => 'tok123',
                'xxl_job.admin_address' => 'http://127.0.0.1:8080',
                'xxl_job.file_logger.dir' => $dir,
            ]);

            $config = (new ConfigFactory())($container);

            $this->assertSame($dir . DIRECTORY_SEPARATOR, $config->getLogFileDir());
            $this->assertDirectoryExists($dir);
        } finally {
            if (is_dir($dir)) {
                rmdir($dir);
            }
        }
    }

    public function testInvokeThrowsWhenEnabledLogDirCreationFails(): void
    {
        $blockingFile = tempnam(sys_get_temp_dir(), 'xxl_job_block_');
        self::assertNotFalse($blockingFile);
        try {
            $container = $this->createContainer([
                'xxl_job.enable' => true,
                'xxl_job.access_token' => 'tok123',
                'xxl_job.admin_address' => 'http://127.0.0.1:8080',
                'xxl_job.file_logger.dir' => $blockingFile . '/nested_logs',
            ]);

            $this->expectException(XxlJobException::class);
            $this->expectExceptionMessage('Failed to create XXL-JOB log directory');
            (new ConfigFactory())($container);
        } finally {
            if (is_file($blockingFile)) {
                unlink($blockingFile);
            }
        }
    }

    public function testInvokeSkipsLogDirCreationWhenDisabled(): void
    {
        $blockingFile = tempnam(sys_get_temp_dir(), 'xxl_job_block_');
        self::assertNotFalse($blockingFile);
        try {
            $container = $this->createContainer([
                'xxl_job.enable' => false,
                'xxl_job.access_token' => 'tok123',
                'xxl_job.admin_address' => 'http://127.0.0.1:8080',
                'xxl_job.file_logger.dir' => $blockingFile . '/nested_logs',
            ]);

            $config = (new ConfigFactory())($container);

            self::assertFalse($config->isEnable());
            self::assertSame($blockingFile . '/nested_logs' . DIRECTORY_SEPARATOR, $config->getLogFileDir());
        } finally {
            if (is_file($blockingFile)) {
                unlink($blockingFile);
            }
        }
    }

    /**
     * 按 key 返回配置值，避免每条用例重复声明十几个 get 期望。
     */
    private function createContainer(array $values): ContainerInterface
    {
        $hyperfConfig = m::mock(ConfigInterface::class);
        $hyperfConfig->shouldReceive('get')->andReturnUsing(
            static fn (string $key, $default = null) => $values[$key] ?? $default
        );
        $hyperfConfig->shouldReceive('has')->andReturn(false);

        $container = m::mock(ContainerInterface::class);
        $container->shouldReceive('get')->with(ConfigInterface::class)->andReturn($hyperfConfig);
        $container->shouldReceive('get')->with(StdoutLoggerInterface::class)->andReturn(m::mock(StdoutLoggerInterface::class));

        return $container;
    }
}
