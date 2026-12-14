# xxl-job-incubator

English | [简体中文](README.md)

This is the PHP version of the XXL-JOB job executor, specially adapted for the Hyperf framework. Compatibility with other frameworks has not been verified.

### Features

- Distributed task scheduling platform
- Tasks can be enabled and disabled at any time
- Logs can be viewed on the server side


## Requirements

> 1. Requires an xxl-job server >= 3.5.0 (executor-group-level AccessToken); for 2.2.0 ~ 3.4.x use version `0.10.*` of this package
> 2. Blocking strategies: all supported
> 3. Process mode is recommended for executing jobs; task termination is complete and safe
> 4. Swoole >= 6.1; when jobs run in coroutine mode, termination is performed via the `cancel` method

## Installation

```
composer require hyperf/xxl-job-incubator
```

> This version only supports xxl-job >= 3.5.0; to integrate with xxl-job 2.2.0 ~ 3.4.x, install version `0.10.*`.

## Usage

### Configuration

Config file: `config/autoload/xxl_job.php`

```php
use function Hyperf\Support\env;

return [
    // Whether to enable xxl-job
    'enable' => env('XXL_JOB_ENABLE', true),
    // xxl-job admin address
    'admin_address' => env('XXL_JOB_ADMIN_ADDRESS', 'http://127.0.0.1:8080/xxl-job-admin'),
    // xxl-job app_name
    'app_name' => env('XXL_JOB_APP_NAME', 'xxl-job-demo'),
    // xxl-job access_token (since 3.5.0 it must match the AccessToken of this app_name in "Executor Management")
    'access_token' => env('XXL_JOB_ACCESS_TOKEN', ''),
    // Whether to allow GLUE (Shell/Python/PHP/NodeJS/PowerShell) jobs; when disabled only BEAN is allowed
    'glue_enabled' => env('XXL_JOB_GLUE_ENABLED', true),
    // xxl-job heartbeat interval
    'heartbeat' => env('XXL_JOB_HEARTBEAT', 30),
    // xxl-job log retention days
    'log_retention_days' => 30,
    // xxl-job executor config
    'executor_server' => [
        // executor host (no Settings, automatically obtained)
        'host' => env('XXL_JOB_EXECUTOR_HOST'),
        // executor port
        'port' => env('XXL_JOB_EXECUTOR_PORT'),
        // executor prefix
        'prefix_url' => env('XXL_JOB_EXECUTOR_PREFIX_URL', 'php-xxl-job')
    ],
    'guzzle_config' => [
        'headers' => [
            'charset' => 'UTF-8',
        ],
        'timeout' => 10,
    ],
    'file_logger' => [
        'dir' => BASE_PATH . '/runtime/xxl_job/logs/',
    ],
];
```

If the config file does not exist, publish it with:

```bash
php bin/hyperf.php vendor:publish hyperf/xxl-job-incubator
```

### Bean Mode (Class Form)

Bean-mode tasks support class-based development; each task corresponds to a PHP class.

Pros: tight integration with Hyperf, easy to manage  
Cons: jobs run inside a coroutine, so the job code must not contain blocking IO; each Job occupies its own class file, which becomes cumbersome when job logic is simple but jobs are numerous
> Swoole executes in process (command-line) mode by default; Swow executes in coroutine mode by default
> To specify the mode manually, set the execution mode via the `XxlJob` attribute
> With Swoole in coroutine mode, the following are unavailable: `killing/terminating tasks` | `blocking strategies` | `task timeout`

#### Write a Job Class

Write a Job class implementing `Hyperf\XxlJob\Handler\JobHandlerInterface` and add the `#[XxlJob('value')]` attribute to the class. The attribute's value corresponds to the JobHandler property of the task created in the admin console, as shown below:

> Tips: You can extend `Hyperf\XxlJob\Handler\AbstractJobHandler` to get the default implementation

```php
namespace App\Job;

use Hyperf\Di\Annotation\Inject;
use Hyperf\XxlJob\Annotation\XxlJob;
use Hyperf\XxlJob\Handler\AbstractJobHandler;
use Hyperf\XxlJob\Logger\JobExecutorLoggerInterface;
use Hyperf\XxlJob\Requests\RunRequest;

#[XxlJob("demoJobClassHandler")]
class DemoJobClass extends AbstractJobHandler
{

    #[Inject]
    protected JobExecutorLoggerInterface $jobExecutorLogger;

    /**
     * Execute the job
     */
    public function execute(RunRequest $request): void
    {
        // Get parameters
        $params = $request->getExecutorParams();
        // Get LogId
        $logId = $request->getLogId();
        $this->jobExecutorLogger->info('demoJobClassHandler...');
        $this->jobExecutorLogger->info('params:' . $params);
        for ($i = 1; $i < 5; ++$i) {
            sleep(2);
            $this->jobExecutorLogger->info($i);
            $this->jobExecutorLogger->info('logId:' . $logId);
            $this->jobExecutorLogger->info('params:' . $params);
        }
    }
}
```

#### Create a Task in the Admin Console

Configure the new task: select `BEAN mode` as the running mode, and fill the JobHandler property with the value defined in the `#[XxlJob]` attribute
![hMvJnQ](https://www.xuxueli.com/doc/static/xxl-job/images/img_ZAsz.png)

### Bean Mode (Method Form)

Method-based development; each task corresponds to a method.

Pros: more flexible than `Bean (class form)`  
Cons: harder to manage when there are many tasks; high code complexity can easily lead to excessive coupling between tasks

#### Write a Job Method

Add the `#[XxlJob('value')]` attribute to any public method of any class. The attribute's value corresponds to the JobHandler property of the task created in the admin console

```php
use Hyperf\XxlJob\Annotation\XxlJob;

class Foo {

    #[XxlJob('demoJobHandler')]
    public function demoJobHandler(){}

}
```

#### Create a Task in the Admin Console

Configure the new task: select `BEAN mode` as the running mode, and fill the JobHandler property with the value defined in the `#[XxlJob]` attribute
![hMvJnQ](https://www.xuxueli.com/doc/static/xxl-job/images/img_ZAsz.png)

#### Examples

```php
namespace App\Job;

use Hyperf\Di\Annotation\Inject;
use Hyperf\XxlJob\Annotation\XxlJob;
use Hyperf\XxlJob\Logger\JobExecutorLoggerInterface;
use Hyperf\XxlJob\Requests\RunRequest;

class DemoJob
{
    
    #[Inject]
    protected JobExecutorLoggerInterface $jobExecutorLogger;
    
    /**
     * 1. Task example.
     */
    #[XxlJob('demoJobHandler')]
    public function demoJobHandler(RunRequest $request)
    {
        // Get parameters
        $params = $request->getExecutorParams();
        // Get logId
        $logId = $request->getLogId();
        $this->jobExecutorLogger->info('params:' . $params);
        for ($i = 1; $i < 5; ++$i) {
            sleep(2);
            $this->jobExecutorLogger->info($i);
            $this->jobExecutorLogger->info('logId:' . $logId);
            $this->jobExecutorLogger->info('params:' . $params);
        }
    }

    /**
     * 2. Sharding broadcast task
     */
    #[XxlJob('shardingJobHandler')]
    public function shardingJobHandler(RunRequest $request)
    {
        // Sharding parameters
        $shardIndex = $request->getBroadcastIndex();
        $shardTotal = $request->getBroadcastTotal();
        $this->jobExecutorLogger->info(sprintf('Sharding params: current shard index = %d, total shards = %d', $shardIndex, $shardTotal));
        // Business logic
        for ($i = 0; $i < $shardTotal; ++$i) {
            if ($i == $shardIndex) {
                $this->jobExecutorLogger->info('Shard %d hit, start processing', $i);
            } else {
                $this->jobExecutorLogger->info('Shard %d ignored', $i);
            }
        }
    }

    /**
     * 3. Execute a command.
     */
    #[XxlJob('commandJobHandler')]
    public function commandJobHandler(RunRequest $request)
    {
        // Get parameters
        // Example: php -v
        $command = $request->getExecutorParams();
        var_dump($command);
        $result = System::exec($command);
        $message = str_replace("\n", '<br>', $result['output']);
        $this->jobExecutorLogger->info($message);
    }

    /**
     * 4. Param task
     *  Parameter example:
     *      "url: http://www.baidu.com\n" +
     *      "method: get".
     */
    #[XxlJob('paramJobHandler')]
    public function paramJobHandler(RunRequest $request)
    {
        $param = $request->getExecutorParams();
        $array = explode(PHP_EOL, $param);
        /** array(2) {
              [0]=>
              string(25) "url: http://www.baidu.com"
              [1]=>
              string(11) "method: get"
            }
         */
        var_dump($param, $array);
    }

    /**
     * 5. Task example: custom logic on task init and destroy.
     */
    #[XxlJob(value: 'demoJob', init: 'initMethod', destroy: 'destroyMethod')]
    public function demoJob()
    {
        $this->jobExecutorLogger->info('demoJob run...');
    }

    public function initMethod()
    {
        $this->jobExecutorLogger->info('initMethod');
    }

    public function destroyMethod()
    {
        $this->jobExecutorLogger->info('destroyMethod');
    }
}
```

### Direct Invocation from the Command Line

Supports invoking registered Job Handlers directly without the XXL-JOB Admin scheduling center, which is convenient for development, debugging and manual triggering.

```bash
# Invoke a registered Handler directly
php bin/hyperf.php execute:xxl-job --handler=demoJobHandler

# Invoke with parameters
php bin/hyperf.php execute:xxl-job --handler=demoJobHandler --params='{"key":"value"}'

# Invoke with a parameter string
php bin/hyperf.php execute:xxl-job --handler=paramJobHandler --params='url: http://www.baidu.com\nmethod: get'
```

| Option | Description |
|------|------|
| `--handler` | (Required) Job handler name, corresponding to the value in the `#[XxlJob]` attribute |
| `--params` | (Optional) Job parameters, retrievable via `RunRequest::getExecutorParams()` once passed |

> This approach constructs a mock `RunRequest` and executes the job directly; `jobId` and `logId` are both 0, and the execution result is not reported back to XXL-JOB Admin.

### Execute by Schedule Record (Internal Command for Process Mode)

The parent process in process mode starts child processes with the following command. `jobId` and `logId` must both be provided and match the record in the current run information file:

```bash
php bin/hyperf.php execute:xxl-job --jobId=100 --logId=10001
```

- `--jobId`: The task ID in XXL-JOB Admin.
- `--logId`: The schedule log ID of this dispatch; it must equal the `logId` in the task's current run information, preventing stale child processes from executing a newer request.
- Providing only `--jobId` without `--logId`, or providing values that do not match the run information, throws an exception and returns a non-zero status.
- This mode is mainly for internal executor scheduling; for manual debugging, prefer the `--handler` method above, which does not depend on the run information file.

### Job Management API (Admin 3.5.0 OpenAPI)

Starting from xxl-job 3.5.0, the admin console provides a set of job management OpenAPIs (`/api/addJob`, `/api/updateJob`, `/api/removeJob`, `/api/startJob`, `/api/stopJob`, `/api/triggerJob`) for third-party integration systems to manage the job lifecycle. **The official executor itself does not call these APIs**; this component wraps them as `JobAdminService` and the `xxl-job:job` command for business systems and ops scripts.

> Only supports xxl-job >= 3.5.0; for older admin consoles use version `0.10.*` of this package.

Authentication reuses the executor configuration: `admin_address`, `app_name`, `access_token` (`ApiRequest` automatically injects `XXL-JOB-ACCESS-TOKEN` and `XXL-JOB-APPNAME`). `jobGroup` is the executor group primary key (`xxl_job_group.id`), which must be obtained from "Executor Management" in the admin console or from the database; it is not the same concept as the `app_name` request header.

#### PHP Calls

```php
use Hyperf\Di\Annotation\Inject;
use Hyperf\XxlJob\Enum\ExecutorBlockStrategyEnum;
use Hyperf\XxlJob\Glue\GlueEnum;
use Hyperf\XxlJob\Service\JobAdminService;

#[Inject]
protected JobAdminService $jobAdminService;

// Add a job, returns the new job ID
$jobId = $this->jobAdminService->addJob([
    'jobGroup' => 1,
    'name' => 'demo job',
    'author' => 'admin',
    'scheduleType' => 'CRON',
    'scheduleConf' => '0 0/1 * * * ?',
    'misfireStrategy' => 'DO_NOTHING',
    'executorRouteStrategy' => 'FIRST',
    'executorHandler' => 'demoJobHandler',
    'executorBlockStrategy' => ExecutorBlockStrategyEnum::SERIAL_EXECUTION,
    'executorTimeout' => 0,
    'executorFailRetryCount' => 0,
    'glueType' => GlueEnum::BEAN,
]);

$this->jobAdminService->updateJob(['id' => $jobId /*, all remaining fields */]);
$this->jobAdminService->startJob($jobId);
$this->jobAdminService->triggerJob($jobId, '{"k":"v"}');
$this->jobAdminService->stopJob($jobId);
$this->jobAdminService->removeJob($jobId);
```

#### Command Line

```bash
# Add (inline JSON or file)
php bin/hyperf.php xxl-job:job add --json='{"jobGroup":1,"name":"demo","author":"admin","scheduleType":"CRON","scheduleConf":"0 0/1 * * * ?","executorRouteStrategy":"FIRST","executorHandler":"demoJobHandler","executorBlockStrategy":"SERIAL_EXECUTION","glueType":"BEAN"}'
php bin/hyperf.php xxl-job:job add --file=/tmp/job.json

# Update (--id overrides the id in the payload)
php bin/hyperf.php xxl-job:job update --id=12 --file=/tmp/job.json

# Start / stop / manual trigger / remove
php bin/hyperf.php xxl-job:job start --id=12
php bin/hyperf.php xxl-job:job stop --id=12
php bin/hyperf.php xxl-job:job trigger --id=12 --executor-param='{"k":"v"}'
php bin/hyperf.php xxl-job:job remove --id=12
```

#### Notes

- Responses are uniformly `{code,msg,data}`; admin business failures also return HTTP 200, and the client converts `code != 200` into `XxlJobException`; `code=502` means trigger rate limiting (100 calls / 30 seconds).
- `executorHandler`: admin unconditionally `trim()`s it; GLUE jobs must also pass an empty string `''`; BEAN jobs must match the value in `#[XxlJob]`.
- `updateJob` is a **full overwrite**, not a patch: `name`/`author` are required, and fields not passed are set to empty/0; `jobGroup` cannot be changed; 3.5.0 does not update `glueType/glueSource/glueRemark` and clears `childJobId`.
- `scheduleConf`: pass an empty string for `NONE`, a valid cron for `CRON`, and seconds >= 1 for `FIX_RATE`.
- Optional values: `scheduleType` = NONE/CRON/FIX_RATE; `misfireStrategy` = DO_NOTHING/FIRE_ONCE_NOW; `executorRouteStrategy` = FIRST/LAST/ROUND/RANDOM/CONSISTENT_HASH/LEAST_FREQUENTLY_USED/LEAST_RECENTLY_USED/FAILOVER/BUSYOVER/SHARDING_BROADCAST; `executorBlockStrategy` = SERIAL_EXECUTION/DISCARD_LATER/COVER_EARLY; `glueType` = BEAN/GLUE_GROOVY/GLUE_SHELL/GLUE_PYTHON/GLUE_NODEJS/GLUE_POWERSHELL/GLUE_PHP.
- `triggerJob` submits a single dispatch (executed asynchronously); when `addressList` is empty, the admin console obtains addresses from the registry.
- The OpenAPI request field is `executorParam` (singular), while the executor trigger body uses `executorParams` (plural); note the difference.
- The ID returned by a successful `addJob` is in the response's `data` field (the official docs say `content`; the source code is authoritative).
- `removeJob` returns success even for a non-existent job ID.

### Glue Script Mode

In this mode, job source code can be maintained in the admin console and edited and updated online through the Web IDE provided by XXL-JOB, so a fixed `JobHandler` is not required.  
Script mode supports multiple scripting languages for job code, including PHP, Python, NodeJS, Shell and PowerShell. Simply select the corresponding mode when creating a task in XXL-JOB; for example, `GLUE(PHP)` means PHP script mode. All script-mode jobs run in a separate process, so blocking IO code is supported in PHP as well.

> To use `Glue script mode`, an Access Token must be configured and `glue_enabled` must be true (the default); when set to false, only BEAN jobs are allowed.

Pros: extremely flexible — job code can be added and modified without restarting, multiple scripting languages are supported, and jobs run in separate processes  
Cons: with a large number of jobs it easily leads to too many processes; script code edited and delivered remotely by XXL-JOB can easily cause security issues; job code can perform operations on the executor's server environment with the same permissions as the Hyperf application


### Installing xxl-job-admin (3.5.0)

#### Initialize the "Scheduling Database"

[Init SQL script](https://github.com/xuxueli/xxl-job/blob/3.5.0/doc/db/tables_xxl_job.sql)

#### Docker Installation

```bash
docker run -d \
-e PARAMS="--spring.datasource.url=jdbc:mysql://127.0.0.1:3306/xxl_job?Unicode=true&characterEncoding=UTF-8&autoReconnect=true&serverTimezone=Asia/Shanghai
--spring.datasource.username=root
--spring.datasource.password=123456" \
-p 8080:8080 --name xxl-job --restart=always xuxueli/xxl-job-admin:3.5.0
```

> Replace: database address / username / password

#### Upgrade Notes for 3.5.0

Since 3.5.0, AccessToken is configured per executor group instead of globally. This package has been adapted to the new protocol and **only supports admin consoles 3.5.0 and above**; to integrate with 3.4.x and earlier, use version `0.10.*` of this package.

1. Run the official upgrade script: `xxl_job_group` adds an `access_token` column and a unique index on `app_name`; the `title`/`job_desc` fields are renamed; the log table adds an `alarm_status` index (see the [official Release Notes](https://github.com/xuxueli/xxl-job/releases/tag/3.5.0)).
2. Check for duplicate app_name before upgrading: `SELECT app_name, COUNT(*) FROM xxl_job_group GROUP BY app_name HAVING COUNT(*) > 1;`. Clean up duplicates first, otherwise the unique index creation fails.
3. In "Executor Management" of the admin console, set an AccessToken for each executor group (pattern `^[a-z][a-z0-9_]*$`, length 4~50), and make sure it exactly matches the executor's `access_token` config; groups whose `access_token` is NULL are rejected for registration/callbacks.
4. The executor's `app_name` must exactly match the executor group's AppName (case-sensitive).
5. Host projects that have already published the config file must re-run `vendor:publish` or manually add `glue_enabled`; otherwise changing `.env` alone has no effect.

### References

For more details on using XXL-JOB, refer to the [official XXL-JOB documentation](https://www.xuxueli.com/xxl-job/#%E3%80%8A%E5%88%86%E5%B8%83%E5%BC%8F%E4%BB%BB%E5%8A%A1%E8%B0%83%E5%BA%A6%E5%B9%B3%E5%8F%B0XXL-JOB%E3%80%8B)
