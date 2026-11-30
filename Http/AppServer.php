<?php

declare(strict_types=1);

namespace Yireo\SwooleApi\Http;

use Laminas\Http\Header\Exception\InvalidArgumentException;
use Laminas\Http\Header\GenericHeader;
use Laminas\Http\Headers;
use Magento\Framework\App\Bootstrap;
use Magento\Framework\App\ErrorHandler;
use Magento\Framework\App\FrontControllerInterface;
use Magento\Framework\App\Http;
use Magento\Framework\App\ObjectManager;
use Magento\Framework\App\Request\Http as Request;
use Magento\Framework\App\State;
use Magento\Framework\Filesystem\DirectoryList;
use Magento\Framework\GraphQl\Query\Fields;
use Magento\Framework\HTTP\PhpEnvironment\Response;
use Magento\Framework\ObjectManager\ConfigLoaderInterface;
use Swoole\Http\Request as SwooleRequest;
use Swoole\Http\Response as SwooleResponse;
use Swoole\Http\Server as SwooleServer;
use Throwable;

class AppServer
{
    private ServerGlobals $serverGlobals;

    private RequestLogger $logger;

    public function __construct(
        private DirectoryList $directory,
        private StateResetter $stateResetter,
        private RequestValidator $requestValidator,
    ) {
    }

    public function run(Bootstrap $bootstrap)
    {
        $config = new ServerConfig(getenv()); // phpcs:ignore Magento2.Functions.DiscouragedFunction
        $logFile = $this->directory->getPath('log').'/swoole.log';
        $this->logger = new RequestLogger($logFile, $config->isDebug());

        $host = $config->getHost();
        $port = $config->getPort();

        $this->logger->log('Starting server on '.$host.' port '.$port);
        $http = new SwooleServer($host, $port, SWOOLE_BASE, SWOOLE_SOCK_TCP);
        $http->set([
            'enable_coroutine' => false,
            'max_request' => $config->getMaxRequest(),
            'package_max_length' => $config->getPackageMaxLength(),
            'http_compression' => false,
            'tcp_fastopen' => true,
            'log_level' => SWOOLE_LOG_ERROR,
            'log_file' => $logFile,
        ]);

        // phpcs:ignore Magento2.Security.Superglobal
        $this->serverGlobals = new ServerGlobals($_SERVER, $config->getTrustedProxies());
        $this->initializeApplication($bootstrap);
        $frontController = $bootstrap->getObjectManager()->get(FrontControllerInterface::class);

        $http->on(
            "request",
            function (SwooleRequest $request, SwooleResponse $response) use ($http, $bootstrap, $frontController) {
                $startTime = microtime(true);
                $json = (string)$request->getContent();
                $status = 500;

                try {
                    $method = (string)($request->server['request_method'] ?? 'GET');
                    if (!$this->requestValidator->isValid($method, $json)) {
                        $status = 400;
                        $this->sendError($response, $status, 'Invalid JSON request');

                        return;
                    }

                    $status = $this->handleRequest($bootstrap, $frontController, $request, $response);
                } catch (Throwable $error) {
                    $status = 500;
                    $this->sendError($response, $status, 'Internal server error');
                    $this->logger->log($this->getErrorDetails($error));
                } finally {
                    $this->resetState($http);
                    $this->logger->logRequest($json, $status, microtime(true) - $startTime);
                }
            }
        );

        $http->start();
    }

    private function handleRequest(
        Bootstrap $bootstrap,
        FrontControllerInterface $frontController,
        SwooleRequest $request,
        SwooleResponse $response
    ): int {
        $this->initializePhpGlobals($request);
        $magentoRequest = $this->initializeRequest($bootstrap, $request);

        /** @var Response $magentoResponse */
        $magentoResponse = $frontController->dispatch($magentoRequest);
        foreach ($magentoResponse->getHeaders() as $header) {
            $response->setHeader($header->getFieldName(), $header->getFieldValue());
        }

        $response->status($magentoResponse->getStatusCode());
        $response->end((string)$magentoResponse->getBody());

        return (int)$magentoResponse->getStatusCode();
    }

    private function resetState(SwooleServer $http): void
    {
        try {
            $this->stateResetter->reset();
        } catch (Throwable $error) {
            $this->logger->log('Stopping worker after failed state reset: '.$this->getErrorDetails($error));
            $http->stop();
        }
    }

    private function sendError(SwooleResponse $response, int $status, string $message): void
    {
        if (!$response->isWritable()) {
            return;
        }

        $response->status($status);
        $response->header('Content-Type', 'application/json');
        $response->end((string)json_encode(['errors' => [['message' => $message]]]));
    }

    private function getErrorDetails(Throwable $error): string
    {
        return sprintf(
            'Error: %s: %s in %s:%d',
            $error::class,
            $error->getMessage(),
            $error->getFile(),
            $error->getLine()
        );
    }

    private function initializeRequest(Bootstrap $bootstrap, SwooleRequest $request): Request
    {
        $newRequest = $bootstrap->getObjectManager()->create(Request::class);
        $httpRequest = $bootstrap->getObjectManager()->get(Request::class);
        $httpRequest->setServer($newRequest->getServer());
        $httpRequest->setRequestUri($newRequest->getRequestUri());
        $httpRequest->setUri($newRequest->getUri());
        $httpRequest->setPathInfo($newRequest->getPathInfo());

        $headers = new Headers;
        $remoteAddress = (string)($request->server['remote_addr'] ?? '');
        $requestHeaders = $this->serverGlobals->filterHeaders($request->header ?? [], $remoteAddress);
        foreach ($requestHeaders as $fieldName => $fieldValue) {
            try {
                $headers->addHeader(new GenericHeader((string)$fieldName, (string)$fieldValue));
            } catch (InvalidArgumentException) {
                continue;
            }
        }

        $httpRequest->setHeaders($headers);
        $httpRequest->setMethod($newRequest->getMethod());
        $httpRequest->setParams($newRequest->getParams());
        $httpRequest->setContent((string)$request->getContent());
        $httpRequest->setPost($newRequest->getPost());

        return $httpRequest;
    }

    // phpcs:disable Magento2.Security.Superglobal
    private function initializePhpGlobals(SwooleRequest $request): void
    {
        $_SERVER = $this->serverGlobals->build($request->header ?? [], $request->server ?? []);
        $_GET = $request->get ?? [];
        $_POST = $request->post ?? [];
        $_COOKIE = $request->cookie ?? [];
        $_FILES = [];

        $GLOBALS['HTTP_RAW_POST_DATA'] = $request->getContent();
    }
    // phpcs:enable Magento2.Security.Superglobal

    private function initializeApplication(Bootstrap $bootstrap)
    {
        $bootstrap->createApplication(Http::class);
        $objectManager = $bootstrap->getObjectManager();

        $handler = new ErrorHandler();
        set_error_handler([$handler, 'handler']);

        $areaCode = 'graphql';
        $objectManager->get(State::class)->setAreaCode($areaCode);
        $configLoader = $objectManager->get(ConfigLoaderInterface::class);
        $objectManager->configure($configLoader->load($areaCode));

        $objectManager->configure([Fields::class => ['shared' => false]]);
    }
}
