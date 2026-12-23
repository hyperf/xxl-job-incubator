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

namespace HyperfTest\XxlJob\Integration\FakeAdmin;

use Hyperf\Coroutine\Coroutine;
use RuntimeException;
use Symfony\Component\Process\Process;

/**
 * @internal
 */
class FakeAdminServer
{
    private Process $process;

    private string $stateDirectory;

    private int $port;

    public function __construct()
    {
        $this->stateDirectory = sys_get_temp_dir() . '/xxl_job_fake_admin_' . uniqid('', true);
        if (! mkdir($this->stateDirectory, 0755, true) && ! is_dir($this->stateDirectory)) {
            throw new RuntimeException(sprintf('Failed to create Fake Admin state directory: %s.', $this->stateDirectory));
        }
        $this->port = $this->findFreePort();
        $this->process = new Process(
            [PHP_BINARY, '-S', '127.0.0.1:' . $this->port, __DIR__ . '/router.php'],
            null,
            ['FAKE_ADMIN_STATE_DIR' => $this->stateDirectory],
        );
        $this->process->start();
        $this->waitUntilReady();
    }

    public function __destruct()
    {
        $this->stop();
    }

    public function url(): string
    {
        return 'http://127.0.0.1:' . $this->port;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function requests(): array
    {
        $file = $this->stateDirectory . '/requests.jsonl';
        if (! is_file($file)) {
            return [];
        }
        $requests = [];
        foreach (file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
            $decoded = json_decode($line, true);
            if (is_array($decoded)) {
                $requests[] = $decoded;
            }
        }
        return $requests;
    }

    /**
     * @return null|array<string, mixed>
     */
    public function waitForCallback(int $logId, float $timeoutSeconds = 10.0): ?array
    {
        $deadline = microtime(true) + $timeoutSeconds;
        do {
            foreach ($this->requests() as $request) {
                if (($request['path'] ?? null) !== '/api/callback' || ! is_array($request['body']['callbackList'] ?? null)) {
                    continue;
                }
                foreach ($request['body']['callbackList'] as $item) {
                    if (is_array($item) && (int) ($item['logId'] ?? 0) === $logId) {
                        return $item;
                    }
                }
            }
            if (microtime(true) >= $deadline) {
                break;
            }
            Coroutine::sleep(0.05);
        } while (true);

        return null;
    }

    public function reset(): void
    {
        $file = $this->stateDirectory . '/requests.jsonl';
        if (is_file($file)) {
            unlink($file);
        }
    }

    public function stop(): void
    {
        if (isset($this->process) && $this->process->isRunning()) {
            $this->process->stop(0);
        }
        if (isset($this->stateDirectory) && is_dir($this->stateDirectory)) {
            $file = $this->stateDirectory . '/requests.jsonl';
            if (is_file($file)) {
                @unlink($file);
            }
            @rmdir($this->stateDirectory);
        }
    }

    private function findFreePort(): int
    {
        $socket = @stream_socket_server('tcp://127.0.0.1:0', $errorCode, $errorMessage);
        if ($socket === false) {
            throw new RuntimeException(sprintf('Failed to allocate a free port: %s', $errorMessage));
        }
        $name = (string) stream_socket_get_name($socket, false);
        fclose($socket);
        $port = (int) substr($name, strrpos($name, ':') + 1);
        if ($port <= 0) {
            throw new RuntimeException(sprintf('Unexpected socket name: %s', $name));
        }
        return $port;
    }

    private function waitUntilReady(): void
    {
        $deadline = microtime(true) + 5.0;
        while (microtime(true) < $deadline) {
            if (! $this->process->isRunning()) {
                throw new RuntimeException('Fake Admin server exited early: ' . $this->process->getErrorOutput());
            }
            $socket = @fsockopen('127.0.0.1', $this->port, $errorCode, $errorMessage, 0.1);
            if (is_resource($socket)) {
                fclose($socket);
                return;
            }
            Coroutine::sleep(0.05);
        }
        $this->stop();
        throw new RuntimeException('Fake Admin server did not become ready in time.');
    }
}
