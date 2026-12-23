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

namespace Hyperf\XxlJob\Requests;

class BaseRequest
{
    public static function create(array $data = []): static
    {
        $obj = new static();
        foreach ($data as $k => $v) {
            // 忽略 null、非字符串键和以 _ 开头的内部属性，默认沿用属性声明值
            if ($v === null || ! is_string($k) || str_starts_with($k, '_') || ! property_exists($obj, $k)) {
                continue;
            }
            $obj->{$k} = $v;
        }
        return $obj;
    }
}
