<?php

namespace Ua0leg\Yii2Mcp\components;

use Ua0leg\Yii2Mcp\Module;
use Yii;
use yii\web\BadRequestHttpException;
use yii\web\IdentityInterface;

/**
 * Minimal OAuth 2.1 Authorization Server for Claude MCP connectors (PKCE + DCR).
 */
final class OAuthService
{
    public const ACCESS_TTL = 86400 * 30;
    public const REFRESH_TTL = 86400 * 90;

    private Module $module;
    private OAuthStore $store;

    public function __construct(Module $module, OAuthStore $store)
    {
        $this->module = $module;
        $this->store = $store;
    }

    public function scope(): string
    {
        return $this->module->oauthScope;
    }

    public function publicBaseUrl(): string
    {
        $configured = rtrim($this->module->publicUrl, '/');
        if ($configured !== '') {
            return $configured;
        }

        return rtrim(Yii::$app->request->hostInfo, '/');
    }

    public function resourceUrl(): string
    {
        return $this->publicBaseUrl() . '/' . ltrim($this->module->mcpPath, '/');
    }

    public function issuer(): string
    {
        return $this->publicBaseUrl();
    }

    public function protectedResourceMetadata(): array
    {
        return [
            'resource'                 => $this->resourceUrl(),
            'authorization_servers'    => [$this->issuer()],
            'scopes_supported'         => [$this->scope()],
            'bearer_methods_supported' => ['header'],
            'resource_name'            => $this->module->serverName,
        ];
    }

    public function authorizationServerMetadata(): array
    {
        $issuer = $this->issuer();

        return [
            'issuer'                                => $issuer,
            'authorization_endpoint'                => $issuer . '/oauth/authorize',
            'token_endpoint'                        => $issuer . '/oauth/token',
            'registration_endpoint'                 => $issuer . '/oauth/register',
            'response_types_supported'              => ['code'],
            'grant_types_supported'                 => ['authorization_code', 'refresh_token'],
            'code_challenge_methods_supported'      => ['S256'],
            'token_endpoint_auth_methods_supported' => ['none'],
            'scopes_supported'                      => [$this->scope(), 'offline_access'],
            'client_id_metadata_document_supported' => true,
        ];
    }

    public function wwwAuthenticateHeader(): string
    {
        if (!$this->module->enableOauth) {
            return sprintf('Bearer realm="%s", scope="%s"', $this->module->serverName, $this->scope());
        }

        $metadataUrl = $this->issuer() . '/.well-known/oauth-protected-resource/' . ltrim($this->module->mcpPath, '/');

        return sprintf(
            'Bearer FAKESECRET_g3h4i5j6k7l8m9n0o1p2="%s", scope="%s"',
            $metadataUrl,
            $this->scope()
        );
    }

    public function registerClient(array $body): array
    {
        $redirectUris = $body['redirect_uris'] ?? null;
        if (!is_array($redirectUris) || $redirectUris === []) {
            throw new BadRequestHttpException('redirect_uris required');
        }

        $clientId = $this->randomToken(24);
        $client = [
            'client_id'                  => $clientId,
            'client_id_issued_at'        => time(),
            'redirect_uris'              => array_values($redirectUris),
            'token_endpoint_auth_method' => 'none',
            'grant_types'                => ['authorization_code', 'refresh_token'],
            'response_types'             => ['code'],
            'client_name'                => $body['client_name'] ?? 'MCP Client',
        ];
        $this->store->saveClient($client);

        return $client;
    }

    public function ensureClient(string $clientId, ?string $redirectUri = null): array
    {
        $client = $this->store->getClient($clientId);
        if ($client) {
            if ($redirectUri !== null && !$this->isAllowedRedirect($client, $redirectUri)) {
                throw new BadRequestHttpException('redirect_uri not registered for client');
            }

            return $client;
        }

        // CIMD: client_id is an https URL of a Client ID Metadata Document
        if (str_starts_with($clientId, 'https://')) {
            $client = [
                'client_id'                  => $clientId,
                'redirect_uris'              => $redirectUri ? [$redirectUri] : [],
                'token_endpoint_auth_method' => 'none',
                'cimd'                       => true,
            ];
            if ($redirectUri) {
                $this->store->saveClient($client);
            }

            return $client;
        }

        throw new BadRequestHttpException('Unknown client_id');
    }

    public function isAllowedRedirect(array $client, string $redirectUri): bool
    {
        foreach ($client['redirect_uris'] as $allowed) {
            if ($allowed === $redirectUri) {
                return true;
            }
            if ($this->isLoopbackFlexibleMatch($allowed, $redirectUri)) {
                return true;
            }
        }

        if (!empty($client['cimd']) && $this->isKnownClaudeRedirect($redirectUri)) {
            return true;
        }

        return false;
    }

    public function createAuthorizationCode(array $params, IdentityInterface $user): string
    {
        $clientId = (string) ($params['client_id'] ?? '');
        $redirectUri = (string) ($params['redirect_uri'] ?? '');
        $codeChallenge = (string) ($params['code_challenge'] ?? '');
        $method = (string) ($params['code_challenge_method'] ?? '');
        $resource = (string) ($params['resource'] ?? $this->resourceUrl());

        if ($clientId === '' || $redirectUri === '' || $codeChallenge === '') {
            throw new BadRequestHttpException('client_id, redirect_uri and code_challenge are required');
        }
        if ($method !== 'S256') {
            throw new BadRequestHttpException('code_challenge_method must be S256');
        }

        $client = $this->ensureClient($clientId, $redirectUri);
        if (!$this->isAllowedRedirect($client, $redirectUri)) {
            if (!in_array($redirectUri, $client['redirect_uris'], true) && $this->isKnownClaudeRedirect($redirectUri)) {
                $client['redirect_uris'][] = $redirectUri;
                $this->store->saveClient($client);
            } elseif (!$this->isAllowedRedirect($client, $redirectUri)) {
                throw new BadRequestHttpException('Invalid redirect_uri');
            }
        }

        $code = $this->randomToken(32);
        $this->store->saveCode($code, [
            'client_id'      => $clientId,
            'redirect_uri'   => $redirectUri,
            'code_challenge' => $codeChallenge,
            'user_id'        => $user->getId(),
            'resource'       => $resource,
            'scope'          => $this->scope(),
        ]);

        return $code;
    }

    public function exchangeToken(array $body): array
    {
        $grant = (string) ($body['grant_type'] ?? '');

        return match ($grant) {
            'authorization_code' => $this->exchangeAuthorizationCode($body),
            'refresh_token'      => $this->exchangeRefreshToken($body),
            default              => throw new BadRequestHttpException('unsupported_grant_type'),
        };
    }

    public function resolveAccessToken(string $accessToken): ?IdentityInterface
    {
        $payload = $this->store->getToken($accessToken);
        if ($payload && ($payload['type'] ?? '') === 'access') {
            return $this->findIdentity((int) $payload['user_id']);
        }

        // Back-compat: raw identity access token / auth_key bearer
        $userClass = $this->module->userClass;

        return $userClass::findIdentityByAccessToken($accessToken);
    }

    private function exchangeAuthorizationCode(array $body): array
    {
        $code = (string) ($body['code'] ?? '');
        $redirectUri = (string) ($body['redirect_uri'] ?? '');
        $clientId = (string) ($body['client_id'] ?? '');
        $verifier = (string) ($body['code_verifier'] ?? '');

        $payload = $this->store->takeCode($code);
        if (!$payload) {
            throw new BadRequestHttpException('invalid_grant');
        }
        if ($payload['client_id'] !== $clientId || $payload['redirect_uri'] !== $redirectUri) {
            throw new BadRequestHttpException('invalid_grant');
        }
        if (!$this->verifyPkce($verifier, $payload['code_challenge'])) {
            throw new BadRequestHttpException('invalid_grant');
        }

        $user = $this->findIdentity((int) $payload['user_id']);
        if (!$user || !$this->module->canAccess($user)) {
            throw new BadRequestHttpException('access_denied');
        }

        return $this->issueTokens((int) $user->getId(), $clientId, $payload['resource'] ?? $this->resourceUrl());
    }

    private function exchangeRefreshToken(array $body): array
    {
        $refresh = (string) ($body['refresh_token'] ?? '');
        $clientId = (string) ($body['client_id'] ?? '');
        $payload = $this->store->getToken($refresh);
        if (!$payload || ($payload['type'] ?? '') !== 'refresh' || ($payload['client_id'] ?? '') !== $clientId) {
            throw new BadRequestHttpException('invalid_grant');
        }

        $this->store->revokeToken($refresh);

        return $this->issueTokens((int) $payload['user_id'], $clientId, $payload['resource'] ?? $this->resourceUrl());
    }

    private function issueTokens(int $userId, string $clientId, string $resource): array
    {
        $access = $this->randomToken(40);
        $refresh = $this->randomToken(40);
        $scope = $this->scope();

        $this->store->saveToken($access, [
            'type'      => 'access',
            'user_id'   => $userId,
            'client_id' => $clientId,
            'resource'  => $resource,
            'scope'     => $scope,
        ], self::ACCESS_TTL);

        $this->store->saveToken($refresh, [
            'type'      => 'refresh',
            'user_id'   => $userId,
            'client_id' => $clientId,
            'resource'  => $resource,
            'scope'     => $scope,
        ], self::REFRESH_TTL);

        return [
            'access_token'  => $access,
            'token_type'    => 'Bearer',
            'expires_in'    => self::ACCESS_TTL,
            'refresh_token' => $refresh,
            'scope'         => $scope,
        ];
    }

    private function findIdentity(int $id): ?IdentityInterface
    {
        $userClass = $this->module->userClass;

        return $userClass::findIdentity($id);
    }

    private function verifyPkce(string $verifier, string $challenge): bool
    {
        if ($verifier === '' || $challenge === '') {
            return false;
        }
        $computed = rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=');

        return hash_equals($challenge, $computed);
    }

    private function randomToken(int $bytes): string
    {
        return rtrim(strtr(base64_encode(random_bytes($bytes)), '+/', '-_'), '=');
    }

    private function isKnownClaudeRedirect(string $uri): bool
    {
        $allowed = [
            'https://claude.ai/api/mcp/auth_callback',
            'https://claude.com/api/mcp/auth_callback',
        ];
        if (in_array($uri, $allowed, true)) {
            return true;
        }

        return (bool) preg_match('#^http://(127\.0\.0\.1|localhost|\[::1\]):\d+/callback$#i', $uri);
    }

    private function isLoopbackFlexibleMatch(string $allowed, string $actual): bool
    {
        $pattern = '#^http://(127\.0\.0\.1|localhost|\[::1\]):\d+(/.*)?$#i';
        if (!preg_match($pattern, $allowed) || !preg_match($pattern, $actual)) {
            return false;
        }
        $a = parse_url($allowed);
        $b = parse_url($actual);

        return ($a['path'] ?? '') === ($b['path'] ?? '');
    }
}
