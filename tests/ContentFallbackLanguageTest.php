<?php

/**
 * params['crelish']['contentFallbackLanguage']: a page language without a translation
 * for a field shows the fallback language's translation instead of the default-language
 * column (a French visitor reads English, not German). Off unless a site sets it.
 * Order per field: exact locale (fr-CH) > language code (fr) > fallback (en) > column.
 *
 * Run with:  php tests/ContentFallbackLanguageTest.php
 */

declare(strict_types=1);

require __DIR__ . '/menu/bootstrap.php';

use giantbits\crelish\components\CrelishTranslationBehavior;
use giantbits\crelish\models\MenuItem;

function itemWith(array $translations): MenuItem
{
    // Every menuApp() starts a fresh database: one menu per app
    static $menus = [];
    $menu = $menus[spl_object_id(Yii::$app)] ??= makeMenu('fallback');
    $item = makeItem($menu, ['label' => 'Termine', 'target_type' => 'url', 'target_url' => '/de/termine']);
    $item->setTranslations($translations);
    $item->save(false);
    return $item;
}

echo "without the setting\n";
menuApp(['languages' => ['de', 'en', 'fr']]);
$onlyEn = itemWith(['en' => ['label' => 'Events']]);
Yii::$app->language = 'fr';
check('no French row: the German column, as before', 'Termine', MenuItem::findOne($onlyEn->uuid)->label);

echo "\nwith contentFallbackLanguage = en\n";
menuApp(['languages' => ['de', 'en', 'fr', 'it'], 'contentFallbackLanguage' => 'en']);
$onlyEn = itemWith(['en' => ['label' => 'Events']]);
$both = itemWith(['en' => ['label' => 'Events'], 'fr' => ['label' => 'Événements']]);
$none = itemWith([]);
$regional = itemWith(['en' => ['label' => 'Events'], 'fr' => ['label' => 'Événements'], 'fr-CH' => ['label' => 'Manifestations']]);

Yii::$app->language = 'fr';
check('no French row: English', 'Events', MenuItem::findOne($onlyEn->uuid)->label);
check('a French row wins over English', 'Événements', MenuItem::findOne($both->uuid)->label);
check('no row at all: the German column', 'Termine', MenuItem::findOne($none->uuid)->label);
check('per field: an untranslated field keeps its column', '/de/termine', MenuItem::findOne($onlyEn->uuid)->target_url);
Yii::$app->language = 'fr-CH';
check('exact locale wins over language code and fallback', 'Manifestations', MenuItem::findOne($regional->uuid)->label);
Yii::$app->language = 'it';
check('another language falls back too', 'Events', MenuItem::findOne($both->uuid)->label);
Yii::$app->language = 'en';
check('English itself: its own row', 'Events', MenuItem::findOne($onlyEn->uuid)->label);
Yii::$app->language = 'de';
check('default language: the column, never the fallback', 'Termine', MenuItem::findOne($onlyEn->uuid)->label);

echo "\nthe fallback never reaches the column\n";
Yii::$app->language = 'fr';
$loaded = MenuItem::findOne($onlyEn->uuid);
$loaded->save(false);
Yii::$app->language = 'de';
check('saving a French-page model keeps the German column', 'Termine', MenuItem::findOne($onlyEn->uuid)->label);
Yii::$app->language = 'fr';
check('withoutTranslations(): the column, no fallback', 'Termine', CrelishTranslationBehavior::withoutTranslations(fn() => MenuItem::findOne($onlyEn->uuid))->label);
check('loadAllTranslations() lists only stored rows (no French invented)', ['en'], array_keys(MenuItem::findOne($onlyEn->uuid)->loadAllTranslations()['label'] ?? []));

echo "\nfallback = the default language: nothing changes\n";
menuApp(['languages' => ['de', 'en', 'fr'], 'contentFallbackLanguage' => 'de']);
$onlyEn = itemWith(['en' => ['label' => 'Events']]);
Yii::$app->language = 'fr';
check('fallback de = the column', 'Termine', MenuItem::findOne($onlyEn->uuid)->label);

shortLinkDone();
