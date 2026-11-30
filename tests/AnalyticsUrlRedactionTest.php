<?php

/**
 * params['crelish']['analytics']['redactQueryParams']: query parameters that never
 * reach the statistics (page URL, first URL, referrer). A portal whose links carry
 * an access token (?token=…) would otherwise show working links to everyone who
 * can read the analytics. Off unless a site lists parameters.
 *
 * Run with:  php tests/AnalyticsUrlRedactionTest.php
 */

declare(strict_types=1);

require __DIR__ . '/shortlink/bootstrap.php';

use giantbits\crelish\components\Analytics\UrlRedactor;

shortLinkApp();

echo "without the setting\n";
check('nothing configured: URL unchanged', 'https://x.test/de/partner/ihf?token=abc&step=2', UrlRedactor::redact('https://x.test/de/partner/ihf?token=abc&step=2'));

shortLinkApp(['analytics' => ['redactQueryParams' => ['token']]]);
echo "with ['token']\n";
check('token removed, other parameters kept in order', 'https://x.test/de/partner/ihf?step=2&lang=de', UrlRedactor::redact('https://x.test/de/partner/ihf?step=2&token=abc&lang=de'));
check('only parameter: no dangling ?', 'https://x.test/de/partner/ihf', UrlRedactor::redact('https://x.test/de/partner/ihf?token=abc'));
check('first parameter', 'https://x.test/a?step=1', UrlRedactor::redact('https://x.test/a?token=abc&step=1'));
check('name is case-insensitive', 'https://x.test/a?step=1', UrlRedactor::redact('https://x.test/a?TOKEN=abc&step=1'));
check('array form token[]', 'https://x.test/a', UrlRedactor::redact('https://x.test/a?token%5B%5D=abc&token[]=d'));
check('empty value and bare name', 'https://x.test/a?b=1', UrlRedactor::redact('https://x.test/a?token=&b=1&token'));
check('fragment kept', 'https://x.test/a?b=1#teil', UrlRedactor::redact('https://x.test/a?token=abc&b=1#teil'));
check('a longer name is not matched', 'https://x.test/a?tokenized=1&mytoken=2', UrlRedactor::redact('https://x.test/a?tokenized=1&mytoken=2'));
check('relative URL', '/de/partner/ihf?step=3', UrlRedactor::redact('/de/partner/ihf?token=abc&step=3'));
check('no query', 'https://x.test/a', UrlRedactor::redact('https://x.test/a'));
check('null stays null', null, UrlRedactor::redact(null));
check('empty stays empty', '', UrlRedactor::redact(''));
check('encoding of kept parameters untouched', 'https://x.test/a?q=a%20b&r=%C3%BC', UrlRedactor::redact('https://x.test/a?q=a%20b&token=x&r=%C3%BC'));

shortLinkApp(['analytics' => ['redactQueryParams' => ['token', ' Key ']]]);
echo "with several names\n";
check('several names, trimmed', 'https://x.test/a?b=1', UrlRedactor::redact('https://x.test/a?key=1&b=1&token=2'));

shortLinkDone();
