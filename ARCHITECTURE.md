# XXL-JOB Incubator 架构设计

## 1. 总体架构

```mermaid
flowchart LR
    subgraph Admin["XXL-JOB Admin（3.5.0+）"]
        A1["调度中心 HTTP API"]
        A2["/api/registry<br/>/api/registryRemove<br/>/api/callback"]
    end

    subgraph Executor["Hyperf 执行器组件"]
        subgraph Worker["HTTP Worker（经典 Swoole）"]
            R["BootAppRouteListener<br/>注册路由 / 扫描 #[XxlJob]"]
            MW["AuthMiddleware<br/>校验 AccessToken + AppName"]
            C["JobController<br/>trigger / log / beat / idleBeat / kill"]
            JS["JobService<br/>校验 handler / GLUE / glue_enabled"]
            DC["DispatcherClient<br/>PipeMessage 投递"]
        end

        subgraph Dispatcher["JobDispatcherProcess（经典 Swoole 独立进程）"]
            OPM["OnPipeMessageListener<br/>解析大消息文件 / 恢复请求"]
            JSE["JobSerialExecutionService<br/>阻塞策略 / 队列 / 调度"]
            GHM["GlueHandlerManager<br/>RunningJobRegistry 登记"]
        end

        subgraph Execution["任务执行层"]
            BH["BeanHandler"]
            SH["ScriptHandler"]
            EC["JobExecutorCoroutine"]
            EP["JobExecutorProcess"]
            SE["ScriptExecutor"]
            CHILD["子进程 JobCommand<br/>BeanCommandHandler"]
        end

        CB["CallbackReporter"]
        GUARD["JobCallbackGuard<br/>回调锁 + done 标记去重"]
        LIFE["MainWorkerStartListener<br/>心跳 / 过期清理<br/>OnShutdownListener 注销"]
        FS["RuntimePaths<br/>日志 / 运行信息 / 锁 / glue 脚本 / pipe 文件"]
        CLI["JobAdminCommand / JobAdminService<br/>任务管理 OpenAPI 客户端"]
    end

    A1 -->|"HTTP /trigger /log /kill"| MW --> C --> JS
    CLI -->|"POST /api/addJob 等"| A1
    JS -->|"经典 Swoole（有 dispatcher）"| DC
    DC -->|"Swoole PipeMessage"| OPM
    JS -->|"协程服务 / Swow（无 dispatcher）"| JSE
    OPM --> JSE --> GHM
    GHM --> BH
    GHM --> SH
    BH --> EC
    BH --> EP
    EP -->|"PHP 子进程"| CHILD
    SH --> SE
    EC --> CB
    EP --> CB
    SE --> CB
    CB --> GUARD
    GUARD -->|"POST /api/callback"| A2
    LIFE -->|"POST /api/registry"| A2
    LIFE -->|"POST /api/registryRemove"| A2
    EC --> FS
    EP --> FS
    SE --> FS
```

## 2. 任务触发与调度链路

```mermaid
flowchart TD
    A["Admin 调用 /trigger"] --> B["AuthMiddleware<br/>校验 XXL-JOB-ACCESS-TOKEN / XXL-JOB-APPNAME"]
    B --> C["JobController::trigger<br/>构造 RunRequest"]
    C --> D["JobService::executorBlockStrategy"]
    D -->|"不支持的 glueType 或 glue_enabled=false 拒绝非 BEAN"| E["返回失败响应"]
    D -->|"BEAN 校验 JobHandler 已注册"| F["JobService::send"]
    F -->|"RuntimeEnvironment::hasDispatcherProcess() = true"| G["DispatcherClient::send<br/>超过 RECV_LENGTH 先落盘 payloadFile"]
    G --> H["JobPipeMessage → JobDispatcherProcess"]
    H --> I["OnPipeMessageListener<br/>resolve() 恢复消息 / 清理临时文件"]
    F -->|"hasDispatcherProcess() = false"| J["JobSerialExecutionService::handle"]
    I --> J
    J --> K{"DispatcherState<br/>是否仍接受任务"}
    K -->|"停机中"| L["回调 SHUTTING_DOWN"]
    K -->|"正常"| M{"执行阻塞策略"}
    M -->|"DISCARD_LATER 且已有运行任务"| N["回调 DISCARD_LATER"]
    M -->|"COVER_EARLY"| O["CoverEarlyQueue<br/>覆盖循环：kill 旧任务 → 等待收尾 → 清空串行队列"]
    M -->|"SERIAL_EXECUTION 默认"| P["SerialQueue + 串行 loop 协程"]
    O --> P
    P --> Q["GlueHandlerManager::handle<br/>RunningJobRegistry::put 登记 JobRun"]
    Q --> R{"glueType"}
    R -->|"BEAN"| S["BeanHandler"]
    R -->|"GLUE_SHELL / PYTHON / PHP / NODEJS / POWERSHELL"| T["ScriptHandler"]
```

## 3. 任务执行与回调链路

```mermaid
flowchart TD
    S["BeanHandler"] --> M{"executionMode"}
    M -->|"coroutine"| EC["JobExecutorCoroutine<br/>同进程协程执行"]
    M -->|"process"| EP["JobExecutorProcess<br/>启动子进程 execute:xxl-job"]
    EP --> CH["子进程 JobCommand<br/>校验 jobId/logId 与运行信息一致"]
    CH --> INV["JobHandlerInvoker<br/>init → method → destroy"]
    EC --> INV

    EC --> T1["超时 watcher<br/>RunningJobRegistry::wait"]
    T1 -->|"超时"| K1["RuntimeEnvironment::cancelCoroutine<br/>Swoole≥6.1 / Swow"]
    EP --> K2["ProcessTreeKiller<br/>校验 PID 身份 / 终止进程树"]

    SH["ScriptHandler<br/>原子写入 glue_scripts/jobId-updatetime.ext"] --> SE["ScriptExecutor<br/>bash / python / php / node / powershell"]
    SE --> K3["ProcessTreeKiller::waitProcess<br/>超时先终止进程树"]

    INV --> EV["AbstractJobExecutor<br/>BeforeJobRun → 任务逻辑 → AfterJobRun"]
    K1 --> EV
    K2 --> EV
    K3 --> EV

    EV --> CB["CallbackReporter"]
    CB --> GUARD["JobCallbackGuard<br/>logId 加锁 + done 标记去重"]
    GUARD --> API["ApiRequest<br/>POST /api/callback（callbackList）"]
```

说明：

- **进程模式**：成功回调由执行任务的子进程发送；父进程负责超时、异常、被杀等失败兜底回调。
- **脚本模式**：`ScriptExecutor` 直接启动脚本子进程，输出写入任务日志；超时/终止使用 `ProcessTreeKiller` 递归终止子进程树。
- **事件分发**：`JobEventDispatcher` 在真正触发事件时再解析 `EventDispatcher`，避免监听器构造期与执行器形成循环依赖。
- **回调去重**：`JobCallbackGuard` 以 `logId` 为维度加锁并写入完成标记，保证同一任务只回调一次；Admin 不可达时保留重试能力。

## 4. Kill 与阻塞策略处理流程

```mermaid
flowchart TD
    K["收到 kill（/kill 或 dispatcher kill 消息）"] --> D["JobSerialExecutionService<br/>drainAndRemove 取出串行队列 + COVER_EARLY 队列"]
    D --> BG["后台协程 failManySafely<br/>回填 KILLED_IN_QUEUE 失败回调"]
    D --> E["记录当前 running 的 logId"]
    E --> F["JobKiller::kill"]
    F --> G["ExecutorResolver::resolveForJob<br/>按 RunInfo.executorType / RunningJobRegistry / glueType 选择执行器"]
    G --> H{"执行器类型"}
    H -->|"coroutine"| I["取消协程 + 回调 STOP_BY_ADMIN"]
    H -->|"process"| J["校验 pid/startTime<br/>killProcessTree 终止进程树"]
    H -->|"script"| L["校验 pid/startTime<br/>killProcessTree 终止脚本进程树"]
    I --> ACK["OnPipeMessageListener 发布 kill ACK"]
    J --> ACK
    L --> ACK
    BG -->|"异步完成"| DONE["更新 Admin 调度日志"]
```

## 5. 执行器生命周期

```mermaid
sequenceDiagram
    participant App as Hyperf 应用启动
    participant Boot as BootAppRouteListener
    participant Worker as HTTP Worker
    participant Admin as XXL-JOB Admin
    participant DP as JobDispatcherProcess
    participant Stop as OnShutdownListener

    App->>Boot: BootApplication 事件
    Boot->>Boot: 扫描 #[XxlJob] 注解并解析 executionMode
    Boot->>Worker: 注册 /prefix/trigger、/log、/beat、/idleBeat、/kill 路由
    Boot->>Boot: 计算执行器 client URL，写入 ExecutorState

    App->>Worker: MainWorkerStart / MainCoroutineServerStart
    Worker->>Admin: POST /api/registry（携带 app_name / URL / AccessToken）
    loop heartbeat 周期
        Worker->>Admin: 心跳续约 /api/registry
    end
    Worker->>Worker: 按 log_retention_days 清理过期日志 / 回调标记 / glue 脚本

    alt 经典 Swoole 且有独立 dispatcher 进程
        App->>DP: 启动 xxl-job-dispatcher.0
        DP->>DP: 清理过期 pipe 文件 → dispatcherState.accept()
        opt max_process_lifetime > 0
            DP->>DP: 到期后 stopAccepting()，等待队列清空
            DP->>Admin: 超时仍有任务则 failPendingJobs(SHUTDOWN_TIMEOUT)
        end
    else 协程风格服务 / Swow
        Note over App,DP: JobDispatcherProcess::isEnable() 返回 false，不绑定独立进程
    end

    App->>Stop: OnShutdown / CoroutineServerStop
    Stop->>Admin: POST /api/registryRemove（只执行一次）
```

## 6. 分层职责速览

| 层级 | 目录 | 主要职责 |
|------|------|----------|
| 入口与生命周期 | `src/Listener`、`src/Process` | 路由注册、注解扫描、心跳注册/注销、dispatcher 进程生命周期 |
| HTTP 接入 | `src/Dispatcher`、`src/Middleware`、`src/Requests` | `trigger/log/beat/idleBeat/kill` 接口、鉴权、请求参数校验 |
| 调度与队列 | `src/Service` | 调度入口、阻塞策略、串行/覆盖队列、任务终止与查询 |
| 任务分发 | `src/Glue`、`src/Handler` | 按 `glueType` 分发、Bean Handler 注册与生命周期调用 |
| 执行器 | `src/Executor` | 协程/进程/脚本三种执行器、超时控制、执行模式解析、事件转发 |
| 进程与文件基础设施 | `src/Infrastructure`、`src/Runtime` | 原子文件、文件锁、进程树探测与终止、运行态路径与状态 |
| 跨进程投递 | `src/Delivery` | PipeMessage、大消息临时文件、kill ACK 文件 |
| Admin 通信 | `src/Api` | Admin HTTP 请求、响应校验、回调去重、执行器注册 |
| 日志 | `src/Logger` | 按 `logId` 写任务日志、控制台调试日志、日志读取 |
| CLI 与 OpenAPI | `src/Command`、`src/Service/JobAdminService.php` | `execute:xxl-job` 任务执行命令、`xxl-job:job` 管理命令 |