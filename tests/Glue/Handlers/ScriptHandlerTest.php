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

namespace HyperfTest\XxlJob\Glue\Handlers;

use Hyperf\XxlJob\Config;
use Hyperf\XxlJob\Executor\ScriptExecutor;
use Hyperf\XxlJob\Glue\Handlers\ScriptHandler;
use Hyperf\XxlJob\Requests\RunRequest;
use Hyperf\XxlJob\Runtime\RuntimePaths;
use Mockery as m;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 * @covers \Hyperf\XxlJob\Glue\Handlers\ScriptHandler
 */
class ScriptHandlerTest extends TestCase
{
    private string $directory;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/xxl_job_script_' . uniqid('', true);
        mkdir($this->directory, 0755, true);
    }

    protected function tearDown(): void
    {
        m::close();
        $remove = function (string $path) use (&$remove): void {
            if (! is_dir($path)) {
                return;
            }
            foreach (array_diff(scandir($path) ?: [], ['.', '..']) as $file) {
                $fullPath = $path . DIRECTORY_SEPARATOR . $file;
                is_dir($fullPath) ? $remove($fullPath) : unlink($fullPath);
            }
            rmdir($path);
        };
        $remove($this->directory);
    }

    public function testWritesScriptAtomicallyAndDispatchesCommandPerGlueType(): void
    {
        $config = new Config();
        $config->setLogFileDir($this->directory . '/logs/');
        $commands = [];
        $scriptExecutor = m::mock(ScriptExecutor::class);
        $scriptExecutor->shouldReceive('runCommand')
            ->twice()
            ->andReturnUsing(static function (RunRequest $request, array $command) use (&$commands): void {
                $commands[] = [$request->getGlueType(), $command];
            });

        $handler = new ScriptHandler(new RuntimePaths($config), $scriptExecutor);
        $shell = $this->createRunRequest(1, 101, 'GLUE_SHELL');
        $python = $this->createRunRequest(2, 102, 'GLUE_PYTHON');

        $handler->handle($shell);
        $handler->handle($python);

        self::assertCount(2, $commands);
        self::assertSame('GLUE_SHELL', $commands[0][0]);
        self::assertSame('bash', $commands[0][1][0]);
        self::assertTrue(str_ends_with($commands[0][1][1], '1-1000.sh'));
        self::assertFileExists($commands[0][1][1]);
        self::assertSame('echo test', file_get_contents($commands[0][1][1]));

        self::assertSame('GLUE_PYTHON', $commands[1][0]);
        self::assertSame('python', $commands[1][1][0]);
        self::assertTrue(str_ends_with($commands[1][1][1], '2-1000.py'));
        self::assertFileExists($commands[1][1][1]);
    }

    public function testIgnoresNonScriptGlueType(): void
    {
        $config = new Config();
        $config->setLogFileDir($this->directory . '/logs/');
        $scriptExecutor = m::mock(ScriptExecutor::class);
        $scriptExecutor->shouldNotReceive('runCommand');

        $handler = new ScriptHandler(new RuntimePaths($config), $scriptExecutor);
        $handler->handle($this->createRunRequest(1, 101, 'BEAN'));
        $this->addToAssertionCount(1);
    }

    private function createRunRequest(int $jobId, int $logId, string $glueType): RunRequest
    {
        return RunRequest::create([
            'jobId' => $jobId,
            'logId' => $logId,
            'logDateTime' => 123456,
            'glueType' => $glueType,
            'glueSource' => 'echo test',
            'glueUpdatetime' => 1000,
        ]);
    }
}
