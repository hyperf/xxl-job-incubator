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

use Hyperf\Codec\Json;
use Hyperf\XxlJob\Exception\XxlJobException;
use Psr\Http\Message\ResponseInterface;
use Throwable;

/**
 * @internal
 */
class AdminResponse
{
    /**
     * 校验并解码 XXL-JOB Admin 的 ReturnT（{code, msg, data}）响应。
     *
     * @throws XxlJobException
     */
    public static function decode(ResponseInterface $response, string $context = 'XXL-JOB admin API'): array
    {
        $statusCode = $response->getStatusCode();
        if ($statusCode >= 400) {
            throw new XxlJobException(sprintf('%s failed with HTTP status %d.', $context, $statusCode));
        }

        $content = trim((string) $response->getBody());
        if ($content === '') {
            throw new XxlJobException(sprintf('%s returned an empty response.', $context));
        }

        try {
            $result = Json::decode($content);
        } catch (Throwable $exception) {
            throw new XxlJobException(sprintf(
                '%s returned invalid JSON: %s; body: %s',
                $context,
                $exception->getMessage(),
                mb_substr($content, 0, 200)
            ), 0, $exception);
        }

        if (! is_array($result)) {
            throw new XxlJobException(sprintf('%s returned an unexpected payload.', $context));
        }

        // admin 业务失败和限流（500/502）也会返回 HTTP 200，必须校验响应体 code
        $code = (int) ($result['code'] ?? 0);
        if ($code !== 200) {
            $message = (string) ($result['msg'] ?? '');
            if ($code === 502) {
                $message = 'rate limited (100 requests / 30 seconds): ' . $message;
            }
            throw new XxlJobException(sprintf('%s failed with code %d: %s', $context, $code, $message));
        }

        return $result;
    }
}
