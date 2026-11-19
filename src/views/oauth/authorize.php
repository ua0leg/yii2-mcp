<?php

use yii\helpers\Html;

/** @var yii\web\View $this */
/** @var yii\base\Model $model */
/** @var array $params */
/** @var string $clientId */
/** @var string $formName */
/** @var string $identityAttr */
/** @var string $passwordAttr */
/** @var string $title */
/** @var string $heading */
/** @var string $hint */

$this->title = $title;
$identityValue = $model->{$identityAttr} ?? '';
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title><?= Html::encode($this->title) ?></title>
    <style>
        body { font-family: system-ui, sans-serif; background: #f4f6f8; margin: 0; padding: 40px 16px; }
        .box { max-width: 420px; margin: 0 auto; background: #fff; border-radius: 8px; padding: 28px; box-shadow: 0 1px 4px rgba(0,0,0,.08); }
        h1 { font-size: 1.25rem; margin: 0 0 8px; }
        p { color: #555; font-size: .95rem; }
        label { display: block; margin: 14px 0 6px; font-size: .9rem; }
        input[type=text], input[type=email], input[type=password] { width: 100%; box-sizing: border-box; padding: 10px; border: 1px solid #ccc; border-radius: 6px; }
        button { margin-top: 18px; width: 100%; padding: 12px; border: 0; border-radius: 6px; background: #1a73e8; color: #fff; font-size: 1rem; cursor: pointer; }
        .error { color: #b00020; font-size: .85rem; margin-top: 6px; }
        .meta { font-size: .8rem; color: #888; margin-top: 16px; word-break: break-all; }
    </style>
</head>
<body>
<div class="box">
    <h1><?= Html::encode($heading) ?></h1>
    <p><?= Html::encode($hint) ?></p>

    <form method="post">
        <input type="hidden" name="<?= Yii::$app->request->csrfParam ?>" value="<?= Yii::$app->request->getCsrfToken() ?>">
        <label for="mcp-login-identity"><?= Html::encode(ucfirst($identityAttr)) ?></label>
        <input type="<?= $identityAttr === 'email' ? 'email' : 'text' ?>"
               id="mcp-login-identity"
               name="<?= Html::encode($formName . '[' . $identityAttr . ']') ?>"
               value="<?= Html::encode((string) $identityValue) ?>"
               required autofocus>
        <?php foreach ($model->getErrors($identityAttr) as $err): ?>
            <div class="error"><?= Html::encode($err) ?></div>
        <?php endforeach; ?>

        <label for="mcp-login-password">Password</label>
        <input type="password"
               id="mcp-login-password"
               name="<?= Html::encode($formName . '[' . $passwordAttr . ']') ?>"
               required>
        <?php foreach ($model->getErrors($passwordAttr) as $err): ?>
            <div class="error"><?= Html::encode($err) ?></div>
        <?php endforeach; ?>

        <button type="submit">Authorize</button>
    </form>

    <div class="meta">Client: <?= Html::encode($clientId) ?></div>
</div>
</body>
</html>
