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

use Hyperf\XxlJob\Config;
use Psr\Container\ContainerInterface;

/**
 * 显式从容器注入 JobCallbackGuard，避免 Hyperf DI 跳过可选构造参数，同时保留 new ApiRequest($config) 兼容性。
 */
class ApiRequestFactory
{
    public function __invoke(ContainerInterface $container): ApiRequest
    {
        return new ApiRequest(
            $container->get(Config::class),
            $container->get(JobCallbackGuard::class),
        );
    }
}
