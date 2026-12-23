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

namespace Hyperf\XxlJob\Glue\Handlers;

use Hyperf\XxlJob\Executor\ScriptExecutor;
use Hyperf\XxlJob\Glue\GlueEnum;
use Hyperf\XxlJob\Infrastructure\Filesystem\AtomicFile;
use Hyperf\XxlJob\Requests\RunRequest;
use Hyperf\XxlJob\Runtime\RuntimePaths;

/**
 * @internal
 */
class ScriptHandler implements GlueHandlerInterface
{
    public function __construct(
        protected RuntimePaths $paths,
        protected ScriptExecutor $scriptExecutor,
    ) {
    }

    public function handle(RunRequest $request)
    {
        $glueType = $request->getGlueType();
        if (! GlueEnum::isExists($glueType) || ! GlueEnum::isScript($glueType)) {
            return;
        }
        $scriptDir = $this->paths->glueScriptDir();
        AtomicFile::ensureDir($scriptDir);

        $filePath = $this->paths->glueScriptFile(
            $request->getJobId(),
            $request->getGlueUpdatetime(),
            GlueEnum::getSuffix($glueType),
        );
        if (! is_file($filePath)) {
            AtomicFile::write($filePath, $request->getGlueSource(), '.glue_');
        }

        $command = [
            GlueEnum::getCmd($glueType),
            $filePath,
            $request->getExecutorParams(),
            (string) $request->getBroadcastIndex(),
            (string) $request->getBroadcastTotal(),
        ];
        $this->scriptExecutor->runCommand($request, $command);
    }
}
