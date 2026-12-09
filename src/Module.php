<?php

namespace Ua0leg\Yii2Mcp;

use Ua0leg\Yii2Mcp\components\LocalMcpRunner;
use Ua0leg\Yii2Mcp\components\OAuthService;
use Ua0leg\Yii2Mcp\components\OAuthStore;
use yii\base\InvalidConfigException;
use yii\base\Module as BaseModule;
use yii\web\IdentityInterface;

/**
 * Yii2 MCP server module (Streamable HTTP + optional OAuth 2.1).
 *
 * Host apps register this module and put #[McpTool] classes under discoveryDirs.
 * URL rules are documented in README and must be added manually.
 */
class Module extends BaseModule
{
    public $controllerNamespace = 'Ua0leg\\Yii2Mcp\\controllers';

    /** MCP server name advertised in initialize */
    public string $serverName = 'Yii2 MCP';

    public string $serverVersion = '1.0.0';

    /**
     * Public HTTPS origin of this app (no trailing slash).
     * Required for Claude OAuth discovery when enableOauth is true.
     */
    public string $publicUrl = '';

    /** Enable OAuth 2.1 AS endpoints (Claude connectors). Bearer auth still works without it. */
    public bool $enableOauth = false;

    public string $oauthScope = 'mcp';

    /** Path alias or absolute path scanned for #[McpTool] classes */
    public string $discoveryPath = '@app';

    /** @var list<string> Relative dirs under discoveryPath */
    public array $discoveryDirs = ['mcp'];

    /** @var list<string> */
    public array $excludeDirs = ['vendor', 'runtime', 'web', 'tests', 'vagrant'];

    /** @var list<string> Host allowlist for DnsRebindingProtectionMiddleware */
    public array $allowedHosts = ['*'];

    /** @var list<string> Origin allowlist for CORS + DNS rebinding protection */
    public array $allowedOrigins = ['*'];

    /** MCP HTTP path used in resource metadata (and URL rules) */
    public string $mcpPath = 'mcp';

    /** Session store directory (alias or absolute). Empty = @runtime/mcp-sessions */
    public string $sessionDir = '';

    /** OAuth file store directory. Empty = @runtime/mcp-oauth */
    public string $oauthStoreDir = '';

    /**
     * Identity class implementing IdentityInterface (must provide findIdentity / findIdentityByAccessToken).
     *
     * @var class-string<IdentityInterface>|null
     */
    public ?string $userClass = null;

    /**
     * Whether the authenticated identity may use MCP / exchange OAuth tokens.
     * Signature: function(IdentityInterface $user): bool
     *
     * @var callable|null
     */
    public $accessChecker = null;

    /**
     * Login form model for /oauth/authorize (must have load(), login(), and identity field + password).
     *
     * @var class-string<\yii\base\Model>|null
     */
    public ?string $loginFormClass = null;

    /** Login form attribute used as username/email field */
    public string $loginIdentityAttribute = 'email';

    public string $loginPasswordAttribute = 'password';

    /**
     * Always show the login form on /oauth/authorize, even if the browser has a signed-in web session.
     * The web session is not used or changed; the OAuth login is in-memory only.
     */
    public bool $forceLogin = false;

    /** Title / heading on the OAuth authorize page */
    public string $authorizeTitle = 'MCP — Sign in';

    public string $authorizeHeading = 'Connect to Claude';

    public string $authorizeHint = 'Sign in to authorize MCP access.';

    /**
     * Explicit tool classes for LocalMcpRunner (in-process OpenAI-style calling).
     * Empty = runner must be constructed with classes by the host app.
     *
     * @var list<class-string>
     */
    public array $toolClasses = [];

    private ?OAuthService $oauthService = null;

    private ?LocalMcpRunner $localRunner = null;

    public function init(): void
    {
        parent::init();
        $this->setViewPath(__DIR__ . '/views');

        if ($this->userClass === null) {
            throw new InvalidConfigException('Ua0leg\\Yii2Mcp\\Module::$userClass is required.');
        }
        if (!is_a($this->userClass, IdentityInterface::class, true)) {
            throw new InvalidConfigException('Ua0leg\\Yii2Mcp\\Module::$userClass must implement IdentityInterface.');
        }
        if ($this->enableOauth && $this->loginFormClass === null) {
            throw new InvalidConfigException('Ua0leg\\Yii2Mcp\\Module::$loginFormClass is required when enableOauth is true.');
        }
        if ($this->accessChecker === null) {
            $this->accessChecker = static fn (IdentityInterface $user): bool => true;
        }
    }

    public function canAccess(IdentityInterface $user): bool
    {
        return (bool) call_user_func($this->accessChecker, $user);
    }

    public function getOauthService(): OAuthService
    {
        if ($this->oauthService === null) {
            $storeDir = $this->oauthStoreDir !== ''
                ? $this->oauthStoreDir
                : \Yii::getAlias('@runtime/mcp-oauth');
            $this->oauthService = new OAuthService($this, new OAuthStore($storeDir));
        }

        return $this->oauthService;
    }

    public function getLocalMcpRunner(): LocalMcpRunner
    {
        if ($this->localRunner === null) {
            $this->localRunner = new LocalMcpRunner($this->toolClasses);
        }

        return $this->localRunner;
    }

    public function resolveSessionDir(): string
    {
        return $this->sessionDir !== ''
            ? $this->sessionDir
            : \Yii::getAlias('@runtime/mcp-sessions');
    }

    /**
     * Suggested urlManager rules (copy into your app config; not auto-registered).
     *
     * @return array<int|string, mixed>
     */
    public static function suggestedUrlRules(string $moduleId = 'mcp', bool $enableOauth = false): array
    {
        $rules = [
            $moduleId => "{$moduleId}/mcp/index",
        ];

        if (!$enableOauth) {
            return $rules;
        }

        return array_merge($rules, [
            '.well-known/oauth-protected-resource/' . $moduleId => "{$moduleId}/oauth/protected-resource",
            '.well-known/oauth-protected-resource'              => "{$moduleId}/oauth/protected-resource",
            '.well-known/oauth-authorization-server'            => "{$moduleId}/oauth/authorization-server",
            '.well-known/openid-configuration'                  => "{$moduleId}/oauth/openid-configuration",
            'oauth/register'                                    => "{$moduleId}/oauth/register",
            'oauth/authorize'                                   => "{$moduleId}/oauth/authorize",
            'oauth/token'                                       => "{$moduleId}/oauth/token",
        ]);
    }
}
