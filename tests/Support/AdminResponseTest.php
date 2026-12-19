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

namespace HyperfTest\XxlJob\Support;

use GuzzleHttp\Psr7\Response;
use Hyperf\XxlJob\Exception\XxlJobException;
use Hyperf\XxlJob\Support\AdminResponse;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 * @covers \Hyperf\XxlJob\Support\AdminResponse
 */
class AdminResponseTest extends TestCase
{
    public function testDecodeSuccess(): void
    {
        $result = AdminResponse::decode(new Response(200, [], '{"code":200,"msg":null,"data":12}'));

        self::assertSame(200, $result['code']);
        self::assertSame(12, $result['data']);
    }

    public function testDecodeRejectsHttpError(): void
    {
        $this->expectException(XxlJobException::class);
        $this->expectExceptionMessage('HTTP status 503');
        AdminResponse::decode(new Response(503, [], '{"code":200}'));
    }

    public function testDecodeRejectsEmptyBody(): void
    {
        $this->expectException(XxlJobException::class);
        $this->expectExceptionMessage('empty response');
        AdminResponse::decode(new Response(200, [], '   '));
    }

    public function testDecodeRejectsInvalidJson(): void
    {
        $this->expectException(XxlJobException::class);
        $this->expectExceptionMessage('invalid JSON');
        AdminResponse::decode(new Response(200, [], '<html>502</html>'));
    }

    public function testDecodeRejectsScalarPayload(): void
    {
        $this->expectException(XxlJobException::class);
        $this->expectExceptionMessage('unexpected payload');
        AdminResponse::decode(new Response(200, [], '123'));
    }

    public function testDecodeRejectsRateLimitWithHint(): void
    {
        $this->expectException(XxlJobException::class);
        $this->expectExceptionMessage('rate limited');
        AdminResponse::decode(new Response(200, [], '{"code":502,"msg":"too fast"}'));
    }
}
