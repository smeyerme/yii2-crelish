<?php

/**
 * Canonical / hreflang without a per-site `params['canonical']['availableLanguages']`:
 * the site's own languages (params['crelish']['languages']) on its own host — never
 * another project's domains (the old default named spielegesellschaft.ch & co., and
 * forum-holzbranche.com went live with it as its canonical address).
 *
 * Run with:  php tests/CanonicalDefaultLanguagesTest.php
 */

declare(strict_types=1);

require __DIR__ . '/shortlink/bootstrap.php';

use giantbits\crelish\helpers\CrelishCanonicalHelper;

echo "Default: the site's own languages, no foreign domain\n";
shortLinkApp(['languages' => ['de', 'en']], ['REQUEST_URI' => '/de/kontakt']);
$helper = new CrelishCanonicalHelper();
check('languages come from params[crelish][languages]', ['de', 'en'], array_keys($helper->availableLanguages));
check('no domain in the default', [], array_filter(array_column($helper->availableLanguages, 'domain')));
check('hreflang codes', ['de', 'en'], array_column($helper->availableLanguages, 'hreflang'));
$canonical = $helper->getCanonicalUrl();
check('canonical stays on the site host', true, str_starts_with($canonical, 'https://forum-holzbau.test/'));
check('no spielegesellschaft anywhere', false, str_contains(json_encode($helper->availableLanguages) . $canonical, 'spielegesellschaft'));

echo "Default without a language list: the app language\n";
shortLinkApp([], [], ['language' => 'fr-CH']);
unset(Yii::$app->params['crelish']['languages']);   // the test app merges a default list back in
$helper = new CrelishCanonicalHelper();
check('falls back to the app language', ['fr'], array_keys($helper->availableLanguages));

echo "Configured languages are used as they are\n";
$configured = ['fr' => ['name' => 'Français', 'hreflang' => 'fr', 'domain' => 'https://example.test']];
shortLinkApp();
Yii::$app->params['canonical']['availableLanguages'] = $configured;
$helper = new CrelishCanonicalHelper();
check('params[canonical][availableLanguages] wins', $configured, $helper->availableLanguages);

shortLinkDone();
