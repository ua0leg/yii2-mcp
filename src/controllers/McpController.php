<?php

namespace Ua0leg\Yii2Mcp\controllers;

use Mcp\Server;
use Mcp\Server\Authorization\AccessToken;
use Mcp\Server\Session\FileSessionStore;
use Mcp\Server\Transport\Http\Middleware\CorsMiddleware;
use Mcp\Server\Transport\Http\Middleware\DnsRebindingProtectionMiddleware;
use Mcp\Server\Transport\StreamableHttpTransport;
use Nyholm\Psr7\Factory\Psr17Factory;
use Psr\Http\Message\ResponseInterface;
use Symfony\Bridge\PsrHttpMessage\Factory\PsrHttpFactory;
use Symfony\Component\HttpFoundation\Request as SymfonyRequest;
use Ua0leg\Yii2Mcp\Module;
use Yii;
use yii\web\Controller;
use yii\web\IdentityInterface;
use yii\web\Response;

/**
 * HTTP MCP endpoint (module route …/mcp/index).
 *
 * Claude connectors: OAuth 2.1 when Module::$enableOauth is true.
 * Also accepts Authorization: Bearer <oauth access token|identity access token>.
 */
class McpController extends Controller
{
    public $enableCsrfValidation = false;

    public function actionIndex()
    {
        Yii::$app->user->enableSession = false;

        /** @var Module $module */
        $module = $this->module;
        $oauth = $module->getOauthService();
        $user = $this->authenticateBearer($module);

        if ($user === null) {
            return $this->jsonUnauthorized($oauth->wwwAuthenticateHeader());
        }

        if (!$module->canAccess($user)) {
            return $this->jsonError(403, 'Access denied');
        }

        Yii::$app->user->setIdentity($user);

        $psr17 = new Psr17Factory();
        $psrHttpFactory = new PsrHttpFactory($psr17, $psr17, $psr17, $psr17);
        $psrRequest = $psrHttpFactory->createRequest(SymfonyRequest::createFromGlobals())
            ->withAttribute(AccessToken::class, new AccessToken(
                [$module->oauthScope],
                [
                    'sub' => (string) $user->getId(),
                ],
            ));

        $server = Server::builder()
            ->setServerInfo($module->serverName, $module->serverVersion)
            ->setDiscovery(
                Yii::getAlias($module->discoveryPath),
                $module->discoveryDirs,
                excludeDirs: $module->excludeDirs,
            )
            ->setSession(new FileSessionStore($module->resolveSessionDir()))
            ->build();

        $transport = new StreamableHttpTransport(
            $psrRequest,
            middleware: [
                new CorsMiddleware(allowedOrigins: $module->allowedOrigins),
                new DnsRebindingProtectionMiddleware(
                    allowedHosts: $module->allowedHosts,
                    allowedOrigins: $module->allowedOrigins,
                ),
            ],
        );

        return $this->fromPsrResponse($server->run($transport));
    }

    private function authenticateBearer(Module $module): ?IdentityInterface
    {
        $header = Yii::$app->request->headers->get('Authorization', '');
        if (!preg_match('/^Bearer\s+(\S+)$/i', $header, $matches)) {
            return null;
        }

        return $module->getOauthService()->resolveAccessToken($matches[1]);
    }

    private function jsonUnauthorized(string $wwwAuthenticate): Response
    {
        Yii::$app->response->format = Response::FORMAT_JSON;
        Yii::$app->response->statusCode = 401;
        Yii::$app->response->headers->set('WWW-Authenticate', $wwwAuthenticate);
        Yii::$app->response->data = [
            'error'   => 'unauthorized',
            'message' => 'OAuth required (Claude connector) or Bearer token',
        ];

        return Yii::$app->response;
    }

    private function jsonError(int $status, string $message): Response
    {
        Yii::$app->response->format = Response::FORMAT_JSON;
        Yii::$app->response->statusCode = $status;
        Yii::$app->response->data = ['error' => $message];

        return Yii::$app->response;
    }

    private function fromPsrResponse(ResponseInterface $psrResponse): Response
    {
        $response = Yii::$app->response;
        $response->format = Response::FORMAT_RAW;
        $response->statusCode = $psrResponse->getStatusCode();

        foreach ($psrResponse->getHeaders() as $name => $values) {
            if (strtolower($name) === 'transfer-encoding') {
                continue;
            }
            foreach ($values as $value) {
                $response->headers->add($name, $value);
            }
        }

        $response->content = (string) $psrResponse->getBody();

        return $response;
    }
}
