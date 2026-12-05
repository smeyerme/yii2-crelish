<?php

/**
 * BrowserLanguage: which language the bare address "/" opens when a site switches on
 * params['crelish']['browserLanguage'] (2026-12-05). A remembered language (the last
 * one visited) wins, then the browser's Accept-Language, then the configured fallback;
 * a request without Accept-Language (crawlers) keeps the site's default language.
 *
 * Run with:  php tests/BrowserLanguageTest.php
 */

declare(strict_types=1);

require __DIR__ . '/shortlink/bootstrap.php';

use giantbits\crelish\components\BrowserLanguage as B;

$offered = ['de', 'en', 'fr', 'it', 'es'];

echo "\nAccept-Language, best first\n";
check('weights and order', ['fr', 'en', 'de'], B::codes('de;q=0.5, fr-CH, en-US;q=0.8'));
check('region folds into its language', ['de'], B::codes('de-CH,de;q=0.9'));
check('q=0 means not acceptable', ['en'], B::codes('fr;q=0, en'));
check('wildcard and junk are ignored', ['it'], B::codes('*, 1x, it-IT;q=0.7'));
check('empty header', [], B::codes(''));

echo "\nThe language \"/\" opens\n";
$on = ['fallback' => 'en'];
check('switched off: always the default', 'de', B::startLanguage($offered, 'de', null, null, 'fr-FR,fr;q=0.9'));
check('Swiss French browser', 'fr', B::startLanguage($offered, 'de', $on, null, 'fr-CH,fr;q=0.9,en;q=0.8'));
check('Italian browser', 'it', B::startLanguage($offered, 'de', $on, null, 'it-IT'));
check('Polish browser with German second', 'de', B::startLanguage($offered, 'de', $on, null, 'pl-PL,pl;q=0.9,de;q=0.6'));
check('Polish browser only: the fallback', 'en', B::startLanguage($offered, 'de', $on, null, 'pl-PL,pl;q=0.9'));
check('no header (crawler): the default', 'de', B::startLanguage($offered, 'de', $on, null, null));
check('remembered language beats the browser', 'es', B::startLanguage($offered, 'de', $on, 'es', 'fr-FR'));
check('remembered language no longer offered', 'fr', B::startLanguage($offered, 'de', $on, 'nl', 'fr-FR'));
check('fallback not offered: the default', 'de', B::startLanguage(['de', 'fr'], 'de', ['fallback' => 'en'], null, 'pl'));
check('true switches it on, fallback = default', 'de', B::startLanguage($offered, 'de', true, null, 'pl'));
check('true still follows the browser', 'en', B::startLanguage($offered, 'de', true, null, 'en-GB'));
check('no language list: every language is offered', 'pl', B::startLanguage([], 'de', true, null, 'pl'));

shortLinkDone();
