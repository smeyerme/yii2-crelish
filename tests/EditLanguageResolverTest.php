<?php

/**
 * Per-record CMS edit language: params['crelish']['editLanguageResolver'].
 *
 * Run with:  php tests/EditLanguageResolverTest.php
 */

declare(strict_types=1);

require __DIR__ . '/shortlink/bootstrap.php';

use giantbits\crelish\components\CrelishBaseController;

shortLinkApp(['languages' => ['de', 'en', 'fr']]);

function setResolver(mixed $resolver): void
{
    $params = Yii::$app->params;
    if ($resolver === null) {
        unset($params['crelish']['editLanguageResolver']);
    } else {
        $params['crelish']['editLanguageResolver'] = $resolver;
    }
    Yii::$app->params = $params;
}

$model = (object)['ctype' => 'event', 'locale' => 'fr'];

echo "initialEditLanguage\n";
check('no resolver: default language', 'de', CrelishBaseController::initialEditLanguage('event', $model));
setResolver(fn(string $ctype, ?object $m) => $m->locale ?? null);
check('resolver gets ctype and model', 'fr', CrelishBaseController::initialEditLanguage('event', $model));
setResolver(fn() => 'xx');
check('unknown language: default', 'de', CrelishBaseController::initialEditLanguage('event', $model));
setResolver(fn() => null);
check('null: default', 'de', CrelishBaseController::initialEditLanguage('event', $model));
setResolver(fn() => throw new RuntimeException('boom'));
check('throwing resolver: default', 'de', CrelishBaseController::initialEditLanguage('event', $model));
setResolver('not-callable-xyz');
check('non-callable: default', 'de', CrelishBaseController::initialEditLanguage('event', $model));
setResolver(fn(string $c, ?object $m) => $m === null ? 'en' : 'fr');
check('null model allowed', 'en', CrelishBaseController::initialEditLanguage('event', null));

echo "\nselector\n";
$controller = new CrelishBaseController('t', Yii::$app);
$controller->ctype = 'event';
$controller->model = $model;
$selector = new ReflectionMethod($controller, 'renderLanguageSelector');
$render = fn(): string => $selector->invoke($controller);

setResolver(null);
$plain = $render();
check('default: de selected', 1, preg_match('/<option value="de" selected>/', $plain));
setResolver(fn() => 'fr');
$resolved = $render();
check('resolver: fr selected', 1, preg_match('/<option value="fr" selected>/', $resolved));
check('resolver: de not selected', 0, preg_match('/<option value="de" selected>/', $resolved));
setResolver(null);
check('opt-out is byte-identical', $plain, $render());

shortLinkDone();
