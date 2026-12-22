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

namespace Hyperf\XxlJob\Glue;

class GlueEnum
{
    public const BEAN = 'BEAN';

    public const GLUE_GROOVY = 'GLUE_GROOVY';

    public const GLUE_SHELL = 'GLUE_SHELL';

    public const GLUE_PYTHON = 'GLUE_PYTHON';

    public const GLUE_PHP = 'GLUE_PHP';

    public const GLUE_NODEJS = 'GLUE_NODEJS';

    public const GLUE_POWERSHELL = 'GLUE_POWERSHELL';

    private const METADATA = [
        self::BEAN => ['desc' => 'BEAN', 'script' => false, 'cmd' => null, 'suffix' => null],
        self::GLUE_GROOVY => ['desc' => 'GLUE(Java)', 'script' => false, 'cmd' => null, 'suffix' => null],
        self::GLUE_SHELL => ['desc' => 'GLUE(Shell)', 'script' => true, 'cmd' => 'bash', 'suffix' => '.sh'],
        self::GLUE_PYTHON => ['desc' => 'GLUE(Python)', 'script' => true, 'cmd' => 'python', 'suffix' => '.py'],
        self::GLUE_PHP => ['desc' => 'GLUE(PHP)', 'script' => true, 'cmd' => 'php', 'suffix' => '.php'],
        self::GLUE_NODEJS => ['desc' => 'GLUE(Nodejs)', 'script' => true, 'cmd' => 'node', 'suffix' => '.js'],
        self::GLUE_POWERSHELL => ['desc' => 'GLUE(PowerShell)', 'script' => true, 'cmd' => 'powershell', 'suffix' => '.ps1'],
    ];

    public static array $enums = [
        self::BEAN => ['BEAN', false, null, null],
        self::GLUE_GROOVY => ['GLUE(Java)', false, null, null],
        self::GLUE_SHELL => ['GLUE(Shell)', true, 'bash', '.sh'],
        self::GLUE_PYTHON => ['GLUE(Python)', true, 'python', '.py'],
        self::GLUE_PHP => ['GLUE(PHP)', true, 'php', '.php'],
        self::GLUE_NODEJS => ['GLUE(Nodejs)', true, 'node', '.js'],
        self::GLUE_POWERSHELL => ['GLUE(PowerShell)', true, 'powershell', '.ps1'],
    ];

    public static function isExists(string $enum): bool
    {
        return isset(self::METADATA[$enum]);
    }

    public static function isScript(string $enum): bool
    {
        return self::METADATA[$enum]['script'];
    }

    public static function getDesc(string $enum): string
    {
        return (string) self::METADATA[$enum]['desc'];
    }

    public static function getSuffix(string $enum): string
    {
        return (string) self::METADATA[$enum]['suffix'];
    }

    public static function getCmd(string $enum): string
    {
        return (string) self::METADATA[$enum]['cmd'];
    }
}
