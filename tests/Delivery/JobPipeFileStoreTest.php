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

namespace HyperfTest\XxlJob\Delivery;

use Hyperf\XxlJob\Config;
use Hyperf\XxlJob\Delivery\JobPipeFileStore;
use Hyperf\XxlJob\Runtime\RuntimePaths;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 * @covers \Hyperf\XxlJob\Delivery\JobPipeFileStore
 */
class JobPipeFileStoreTest extends TestCase
{
    public function testCleanupRemovesOnlyExpiredPayloadsAndLegacyFiles(): void
    {
        $config = new Config();
        $config->setAppName('payload-cleanup-test');
        $config->setLogFileDir('/tmp/payload-cleanup-' . uniqid('', true));
        $store = new JobPipeFileStore(new RuntimePaths($config));
        $legacy = sys_get_temp_dir() . '/xxl_job_pipe_legacy_' . uniqid('', true);
        try {
            $expired = $store->putPayload('expired');
            $fresh = $store->putPayload('fresh');
            file_put_contents($legacy, 'legacy');
            touch($expired, time() - 400);
            touch($legacy, time() - 400);

            $store->cleanup(300);

            self::assertFileDoesNotExist($expired);
            self::assertFileDoesNotExist($legacy);
            self::assertFileExists($fresh);
        } finally {
            if (is_file($legacy)) {
                unlink($legacy);
            }
            $store->cleanup(-1);
            if (is_dir($store->getDirectory())) {
                rmdir($store->getDirectory());
            }
        }
    }

    public function testCleanupRemovesExpiredLegacyAndStaleDirectoriesEvenWhenCurrentDirMissing(): void
    {
        $config = new Config();
        $config->setAppName('missing-dir-cleanup-test');
        $config->setLogFileDir('/tmp/missing-dir-cleanup-' . uniqid('', true));
        $store = new JobPipeFileStore(new RuntimePaths($config));
        self::assertDirectoryDoesNotExist($store->getDirectory());

        $legacy = sys_get_temp_dir() . '/xxl_job_pipe_legacy_missing_' . uniqid('', true);
        $staleDir = sys_get_temp_dir() . '/xxl_job_pipe_stale_' . uniqid('', true);
        $stalePayload = $staleDir . '/payload_old';
        $activeDir = sys_get_temp_dir() . '/xxl_job_pipe_active_' . uniqid('', true);
        $activePayload = $activeDir . '/payload_fresh';

        try {
            file_put_contents($legacy, 'legacy');
            touch($legacy, time() - 400);

            mkdir($staleDir, 0755, true);
            file_put_contents($stalePayload, 'old');
            touch($stalePayload, time() - 400);
            touch($staleDir, time() - 400);

            mkdir($activeDir, 0755, true);
            file_put_contents($activePayload, 'fresh');

            $store->cleanup(300);

            self::assertFileDoesNotExist($legacy);
            self::assertFileDoesNotExist($stalePayload);
            self::assertDirectoryDoesNotExist($staleDir);
            self::assertDirectoryExists($activeDir);
            self::assertFileExists($activePayload);
        } finally {
            @unlink($legacy);
            @unlink($stalePayload);
            @rmdir($staleDir);
            @unlink($activePayload);
            @rmdir($activeDir);
        }
    }
}
