<?php

/**
 * The one-time script that tells the embedding window a save went through.
 *
 * Run with:  php tests/OverlaySaveSignalTest.php
 */

declare(strict_types=1);

require __DIR__ . '/shortlink/bootstrap.php';

use giantbits\crelish\components\OverlaySaveSignal;

shortLinkApp();

check('nothing remembered gives no script', '', OverlaySaveSignal::consumeScript());

OverlaySaveSignal::remember('sponsor', 'u-1');
$script = OverlaySaveSignal::consumeScript();
foreach (['"type":"saved"', '"ctype":"sponsor"', '"uuid":"u-1"', '"source":"crelish"', 'window.parent !== window', 'window.location.origin'] as $needle) {
    check("script contains $needle", true, str_contains($script, $needle));
}
check('second call is empty', '', OverlaySaveSignal::consumeScript());

OverlaySaveSignal::remember('</script><b>', "u'\"&");
$script = OverlaySaveSignal::consumeScript();
check('script has exactly one closing tag (its own)', 1, substr_count($script, '</script'));
$start = strpos($script, 'postMessage(') + strlen('postMessage(');
$payload = substr($script, $start, strrpos($script, ', window.location.origin') - $start);
check('payload has no raw <', false, str_contains($payload, '<'));
check('payload has no raw >', false, str_contains($payload, '>'));
check('payload has no raw single quote', false, str_contains($payload, "'"));
check('payload has no raw ampersand', false, str_contains($payload, '&'));
check('payload still decodes to the original values', ['source' => 'crelish', 'type' => 'saved', 'ctype' => '</script><b>', 'uuid' => "u'\"&"], json_decode($payload, true));
check('payload quotes are only the 8 structural ones', 16, substr_count($payload, '"'));

// The CMS layout calls overlay_save_signal() as a Twig function: every CMS page fails to compile without it
shortLinkApp([], [], ['components' => ['view' => ['renderers' => [
    'twig' => array_merge(\giantbits\crelish\config\ComponentsConfig::getConfig()['view']['renderers']['twig'], ['cachePath' => false]),
]]]]);
$registerTwig = new ReflectionMethod(\giantbits\crelish\Bootstrap::class, 'registerTwigGlobals');
$registerTwig->invoke(new \giantbits\crelish\Bootstrap());
$twig = Yii::createObject(Yii::$app->view->renderers['twig'])->twig;
check('overlay_save_signal is a Twig function', true, $twig->getFunction('overlay_save_signal') !== null);
try {
    $twig->parse($twig->tokenize(new \Twig\Source(file_get_contents(dirname(__DIR__) . '/views/layouts/crelish.twig'), 'crelish.twig')));
    $parsed = 'ok';
} catch (\Throwable $e) {
    $parsed = get_class($e) . ': ' . $e->getMessage();
}
check('the CMS layout compiles', 'ok', $parsed);

shortLinkDone();
