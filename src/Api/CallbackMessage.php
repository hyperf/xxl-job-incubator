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

/**
 * @internal
 */
final class CallbackMessage
{
    public const STOP_BY_ADMIN = 'Job toStop, stopReason:scheduling center kill job.';

    public const KILLED_RUNNING = 'scheduling center kill job. [job running, killed]';

    public const KILLED_IN_QUEUE = 'scheduling center kill job. [job not executed, in the job queue, killed.]';

    public const COVER_EARLY = 'block strategy effect：Cover Early [job running, killed]';

    public const COVER_EARLY_KILL_FAILED = 'block strategy effect：Cover Early [failed to kill the running job]';

    public const COVER_EARLY_WAIT_TIMEOUT = 'block strategy effect：Cover Early [timed out waiting for the running job to stop]';

    public const DISCARD_LATER = 'block strategy effect：Discard Later';

    public const QUEUE_FULL = 'Job queue is full, please try again later.';

    public const COVER_EARLY_QUEUE_FULL = 'CoverEarly job queue is full, please try again later.';

    public const SHUTTING_DOWN = 'XXL-JOB dispatcher is shutting down; please retry later.';

    public const SHUTDOWN_TIMEOUT = 'XXL-JOB dispatcher exceeded graceful shutdown timeout; job not completed.';
}
