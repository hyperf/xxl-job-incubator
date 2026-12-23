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

namespace Hyperf\XxlJob\Listener;

use Exception;
use Hyperf\Contract\ConfigInterface;
use Hyperf\Contract\IPReaderInterface;
use Hyperf\Contract\StdoutLoggerInterface;
use Hyperf\Di\Annotation\AnnotationCollector;
use Hyperf\Event\Contract\ListenerInterface;
use Hyperf\Framework\Event\BootApplication;
use Hyperf\HttpServer\Router\DispatcherFactory;
use Hyperf\Server\ServerInterface;
use Hyperf\Support\Network;
use Hyperf\XxlJob\Annotation\XxlJob;
use Hyperf\XxlJob\Config;
use Hyperf\XxlJob\Dispatcher\XxlJobRoute;
use Hyperf\XxlJob\Handler\JobHandlerDefinition;
use Hyperf\XxlJob\Handler\JobHandlerInterface;
use Hyperf\XxlJob\Handler\JobHandlerManager;
use Hyperf\XxlJob\Infrastructure\Engine\RuntimeEnvironment;
use Hyperf\XxlJob\Runtime\ExecutorState;
use Psr\Container\ContainerInterface;

/**
 * @internal
 */
class BootAppRouteListener implements ListenerInterface
{
    public function __construct(
        protected JobHandlerManager $jobHandlerManager,
        protected ConfigInterface $config,
        protected StdoutLoggerInterface $logger,
        protected DispatcherFactory $dispatcherFactory,
        protected XxlJobRoute $xxlJobRoute,
        protected Config $xxlConfig,
        protected RuntimeEnvironment $runtimeEnvironment,
        protected ExecutorState $executorState,
        protected ContainerInterface $container,
    ) {
    }

    public function listen(): array
    {
        return [
            BootApplication::class,
        ];
    }

    /**
     * @throws Exception
     */
    public function process(object $event): void
    {
        if (! $this->xxlConfig->isEnable()) {
            return;
        }
        $this->initAnnotationRoute();

        $executorServerPrefixUrl = $this->xxlConfig->getExecutorServerPrefixUrl();
        $executorServerHost = $this->xxlConfig->getExecutorServerHost();
        $executorServerPort = $this->xxlConfig->getExecutorServerPort();

        $servers = $this->config->get('server.servers');
        if (! is_array($servers)) {
            $servers = [];
        }
        $httpServerRouter = null;
        $serverConfig = null;
        foreach ($servers as $server) {
            $router = $this->dispatcherFactory->getRouter($server['name']);
            if (empty($httpServerRouter) && $server['type'] == ServerInterface::SERVER_HTTP) {
                $httpServerRouter = $router;
                $serverConfig = $server;
            }
        }
        if (empty($httpServerRouter)) {
            $this->logger->warning('XXL-JOB HTTP Service is not ready.');
            $this->executorState->markHttpServiceUnavailable();
            return;
        }

        if (! empty($executorServerPrefixUrl)) {
            $executorServerPrefixUrl = trim($executorServerPrefixUrl, '/') . '/';
        } else {
            $executorServerPrefixUrl = '';
        }
        $this->xxlJobRoute->add($httpServerRouter, $executorServerPrefixUrl);

        if (empty($executorServerHost)) {
            if ($this->container->has(IPReaderInterface::class)) {
                $executorServerHost = $this->container->get(IPReaderInterface::class)->read();
            } else {
                $executorServerHost = $serverConfig['host'];
                if (in_array($executorServerHost, ['0.0.0.0', 'localhost'])) {
                    $executorServerHost = Network::ip();
                }
            }
        }
        $configuredPort = $this->config->get('xxl_job.executor_server.port');
        if ($configuredPort === null || $configuredPort === '' || (int) $configuredPort <= 0) {
            $executorServerPort = $serverConfig['port'];
        }

        $scheme = $executorServerPort == 443 ? 'https' : 'http';
        $url = sprintf('%s://%s:%s/%s', $scheme, $executorServerHost, $executorServerPort, $executorServerPrefixUrl);
        $this->logger->debug(sprintf('XXL-JOB Executor client URL: %s', $url));
        $this->executorState->setClientUrl($url);
    }

    /**
     * @throws Exception
     */
    protected function initAnnotationRoute(): void
    {
        $methods = AnnotationCollector::getMethodsByAnnotation(XxlJob::class);

        foreach ($methods as $method) {
            $annotation = $method['annotation'];
            if ($annotation instanceof XxlJob) {
                $this->jobHandlerManager->registerJobHandler(
                    $annotation->value,
                    new JobHandlerDefinition(
                        $method['class'],
                        $method['method'],
                        $annotation->init,
                        $annotation->destroy,
                        $this->resolveExecutionMode($annotation)
                    )
                );
            }
        }

        $classes = AnnotationCollector::getClassesByAnnotation(XxlJob::class);
        foreach ($classes as $className => $annotation) {
            if (! is_subclass_of($className, JobHandlerInterface::class)) {
                throw new Exception(sprintf('The %s job should be implement the %s interface', $className, JobHandlerInterface::class));
            }
            if ($annotation instanceof XxlJob) {
                $this->jobHandlerManager->registerJobHandler(
                    $annotation->value,
                    new JobHandlerDefinition(
                        $className,
                        'execute',
                        'init',
                        'destroy',
                        $this->resolveExecutionMode($annotation)
                    )
                );
            }
        }
    }

    protected function resolveExecutionMode(XxlJob $annotation): string
    {
        $executionMode = $annotation->executionMode ?: $this->xxlConfig->getExecutionMode();
        if ($executionMode === XxlJob::PROCESS) {
            return XxlJob::PROCESS;
        }
        if ($executionMode === XxlJob::COROUTINE) {
            return XxlJob::COROUTINE;
        }
        return $this->runtimeEnvironment->defaultExecutionMode();
    }
}
