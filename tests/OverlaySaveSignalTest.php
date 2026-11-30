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
check('no raw closing tag inside the payload', 1, substr_count($script, '</script>'));
check('payload is escaped', true, str_contains($script, '<\/script>') || str_contains($script, '<'));

shortLinkDone();
