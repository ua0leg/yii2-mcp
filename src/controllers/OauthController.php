<?php

namespace Ua0leg\Yii2Mcp\controllers;

use Ua0leg\Yii2Mcp\Module;
use Yii;
use yii\base\Model;
use yii\web\BadRequestHttpException;
use yii\web\Controller;
use yii\web\IdentityInterface;
use yii\web\NotFoundHttpException;
use yii\web\Response;

/**
 * Minimal OAuth 2.1 AS for Claude MCP connectors (only when Module::$enableOauth).
 */
class OauthController extends Controller
{
    public function init()
    {
        parent::init();
        Yii::$app->user->enableSession = true;
    }

    public function beforeAction($action)
    {
        /** @var Module $module */
        $module = $this->module;
        if (!$module->enableOauth) {
            throw new NotFoundHttpException('OAuth is disabled for this MCP module.');
        }

        if (in_array($action->id, ['register', 'token', 'protected-resource', 'authorization-server', 'openid-configuration'], true)) {
            $this->enableCsrfValidation = false;
        }

        return parent::beforeAction($action);
    }

    public function actionProtectedResource()
    {
        return $this->json($this->oauth()->protectedResourceMetadata());
    }

    public function actionAuthorizationServer()
    {
        return $this->json($this->oauth()->authorizationServerMetadata());
    }

    public function actionOpenidConfiguration()
    {
        return $this->json($this->oauth()->authorizationServerMetadata());
    }

    public function actionRegister()
    {
        if (!Yii::$app->request->isPost) {
            throw new BadRequestHttpException('POST required');
        }

        $client = $this->oauth()->registerClient($this->requestBody());
        Yii::$app->response->statusCode = 201;

        return $this->json($client);
    }

    public function actionAuthorize()
    {
        /** @var Module $module */
        $module = $this->module;
        $params = Yii::$app->request->get();
        $required = ['response_type', 'client_id', 'redirect_uri', 'code_challenge', 'code_challenge_method'];
        foreach ($required as $key) {
            if (empty($params[$key])) {
                throw new BadRequestHttpException($key . ' is required');
            }
        }
        if ($params['response_type'] !== 'code') {
            throw new BadRequestHttpException('response_type must be code');
        }

        $this->oauth()->ensureClient((string) $params['client_id'], (string) $params['redirect_uri']);

        if ($module->forceLogin) {
            Yii::$app->user->enableSession = false;
            Yii::$app->user->enableAutoLogin = false;
        }

        $complete = function (IdentityInterface $user) use ($params, $module) {
            if (!$module->canAccess($user)) {
                return null;
            }
            $code = $this->oauth()->createAuthorizationCode($params, $user);

            return $this->buildRedirect((string) $params['redirect_uri'], [
                'code'  => $code,
                'state' => $params['state'] ?? null,
            ]);
        };

        if (!Yii::$app->user->isGuest && ($redirect = $complete(Yii::$app->user->identity))) {
            return $this->redirect($redirect);
        }

        /** @var Model $model */
        $model = Yii::createObject($module->loginFormClass);
        $formName = $model->formName();
        $identityAttr = $module->loginIdentityAttribute;
        $passwordAttr = $module->loginPasswordAttribute;

        if ($model->load(Yii::$app->request->post()) && method_exists($model, 'login') && $model->login()) {
            /** @var IdentityInterface $user */
            $user = Yii::$app->user->identity;
            if ($redirect = $complete($user)) {
                return $this->redirect($redirect);
            }
            $model->addError($passwordAttr, 'This account is not allowed to authorize MCP');
        }

        $this->layout = false;

        return $this->render('authorize', [
            'model'         => $model,
            'params'        => $params,
            'clientId'      => $params['client_id'],
            'formName'      => $formName,
            'identityAttr'  => $identityAttr,
            'passwordAttr'  => $passwordAttr,
            'title'         => $module->authorizeTitle,
            'heading'       => $module->authorizeHeading,
            'hint'          => $module->authorizeHint,
        ]);
    }

    public function actionToken()
    {
        if (!Yii::$app->request->isPost) {
            throw new BadRequestHttpException('POST required');
        }

        try {
            return $this->json($this->oauth()->exchangeToken($this->requestBody()));
        } catch (BadRequestHttpException $e) {
            Yii::$app->response->statusCode = 400;

            return $this->json([
                'error'             => 'invalid_grant',
                'error_description' => $e->getMessage(),
            ]);
        }
    }

    private function oauth()
    {
        /** @var Module $module */
        $module = $this->module;

        return $module->getOauthService();
    }

    private function requestBody(): array
    {
        $body = Yii::$app->request->getBodyParams();
        if ($body === []) {
            $raw = json_decode(Yii::$app->request->rawBody, true);
            $body = is_array($raw) ? $raw : [];
        }

        return $body;
    }

    private function buildRedirect(string $redirectUri, array $query): string
    {
        $query = array_filter($query, static fn ($v) => $v !== null && $v !== '');
        $sep = str_contains($redirectUri, '?') ? '&' : '?';

        return $redirectUri . $sep . http_build_query($query);
    }

    private function json(array $data): Response
    {
        Yii::$app->response->format = Response::FORMAT_JSON;
        Yii::$app->response->headers->set('Access-Control-Allow-Origin', '*');
        Yii::$app->response->headers->set('Cache-Control', 'no-store');
        Yii::$app->response->data = $data;

        return Yii::$app->response;
    }
}
