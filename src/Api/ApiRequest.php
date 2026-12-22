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

namespace Hyperf\XxlJob\Api;

use GuzzleHttp\Client;
use GuzzleHttp\Exception\GuzzleException;
use GuzzleHttp\RequestOptions;
use Hyperf\XxlJob\Config;
use Hyperf\XxlJob\Exception\XxlJobException;
use Hyperf\XxlJob\Runtime\RuntimePaths;
use Psr\Http\Message\ResponseInterface;

class ApiRequest
{
    protected Config $config;

    private ?JobCallbackGuard $callbackGuard;

    public function __construct(Config $config, ?JobCallbackGuard $callbackGuard = null)
    {
        $this->config = $config;
        $this->callbackGuard = $callbackGuard;
    }

    /**
     * @throws GuzzleException
     */
    public function request(string $method, string $uri, array $options = []): ResponseInterface
    {
        $token = $this->config->getAccessToken();
        $uri = $this->config->getServerUrlPath() . $uri;
        $token && $options[RequestOptions::HEADERS]['XXL-JOB-ACCESS-TOKEN'] = $token;
        // 3.5.0 起 admin 按 appname 定位执行器组的 access_token，必须随请求携带
        $appName = $this->config->getAppName();
        $appName !== '' && $options[RequestOptions::HEADERS]['XXL-JOB-APPNAME'] = $appName;
        return $this->createClient()->request($method, $uri, $options);
    }

    public function createClient(): Client
    {
        $config = array_merge($this->config->getGuzzleConfig(), [
            'base_uri' => $this->config->getBaseUri(),
        ]);
        return new Client($config);
    }

    /**
     * @throws XxlJobException
     */
    public function call(string $uri, array $body, ?string $context = null): array
    {
        [, $decoded] = $this->sendAndDecode($uri, $body, $context ?? sprintf('XXL-JOB admin API %s', $uri));
        return $decoded;
    }

    /**
     * @throws XxlJobException
     */
    public function registry(string $registryKey, string $registryValue): ResponseInterface
    {
        $body = [
            'registryGroup' => 'EXECUTOR',
            'registryKey' => $registryKey,
            'registryValue' => $registryValue,
        ];
        [$response] = $this->sendAndDecode('/api/registry', $body, 'XXL-JOB registry');
        return $response;
    }

    /**
     * @throws XxlJobException
     */
    public function registryRemove(string $registryKey, string $registryValue): ResponseInterface
    {
        $body = [
            'registryGroup' => 'EXECUTOR',
            'registryKey' => $registryKey,
            'registryValue' => $registryValue,
        ];
        [$response] = $this->sendAndDecode('/api/registryRemove', $body, 'XXL-JOB registryRemove');
        return $response;
    }

    /**
     * @param null|mixed $handleMsg
     * @throws GuzzleException
     */
    public function callback(int $logId, int $logDateTime, int $handleCode = 200, $handleMsg = null): ?ResponseInterface
    {
        if ($logId <= 0) {
            return null;
        }
        return $this->callbackGuard()->execute($logId, function () use ($logId, $logDateTime, $handleCode, $handleMsg): ResponseInterface {
            return $this->sendCallback([$this->buildCallbackItem($logId, $logDateTime, $handleCode, $handleMsg)]);
        });
    }

    public function multipleCallback(array $data, int $handleCode = 200, $handleMsg = null): ?ResponseInterface
    {
        if (empty($data)) {
            return null;
        }
        $items = [];
        foreach ($data as $item) {
            $items[$item['logId']] = $item;
        }

        $response = null;
        // 分片限制同时持有的文件锁数量，避免大批量失败回调耗尽进程文件句柄
        foreach (array_chunk($items, 50, true) as $chunk) {
            $response = $this->callbackGuard()->executeMany(array_keys($chunk), function (array $pendingIds) use ($chunk, $handleCode, $handleMsg): ResponseInterface {
                $body = [];
                foreach ($pendingIds as $logId) {
                    $item = $chunk[$logId];
                    $body[] = $this->buildCallbackItem(
                        $logId,
                        (int) ($item['logDateTime'] ?? 0),
                        $item['handleCode'] ?? $handleCode,
                        $item['handleMsg'] ?? $handleMsg
                    );
                }
                return $this->sendCallback($body);
            });
        }
        return $response;
    }

    protected function buildCallbackItem(int $logId, int $logDateTime, int $handleCode, $handleMsg): array
    {
        // 3.5.0 回调体字段：logDateTime
        return [
            'logId' => $logId,
            'logDateTime' => $logDateTime,
            'handleCode' => $handleCode,
            'handleMsg' => $handleMsg,
        ];
    }

    protected function sendCallback(array $items): ResponseInterface
    {
        [$response] = $this->sendAndDecode('/api/callback', ['callbackList' => $items], 'XXL-JOB callback');
        return $response;
    }

    /**
     * @return array{0: ResponseInterface, 1: array}
     * @throws XxlJobException
     */
    protected function sendAndDecode(string $uri, array $body, string $context): array
    {
        try {
            $response = $this->request('POST', $uri, [
                RequestOptions::JSON => $body,
            ]);
        } catch (GuzzleException $exception) {
            throw new XxlJobException(sprintf('%s request failed: %s', $context, $exception->getMessage()), 0, $exception);
        }

        return [$response, AdminResponse::decode($response, $context)];
    }

    protected function callbackGuard(): JobCallbackGuard
    {
        return $this->callbackGuard ??= new JobCallbackGuard(new RuntimePaths($this->config));
    }
}
