<?php

namespace giantbits\crelish\components;

use Yii;
use yii\web\Cookie;

/**
 * The language the bare address "/" opens on a site with language prefixes
 * (params['crelish']['langprefix']).
 *
 * Off by default: "/" leads to the app language, as before. A site switches it on with
 *
 *     'crelish' => [
 *         'browserLanguage' => ['fallback' => 'en'],   // or true: fallback = app language
 *     ],
 *
 * and then "/" leads to, in this order:
 *  1. the language last visited (cookie COOKIE, set on any page under /<lang>/, so a
 *     choice made with the language switch sticks);
 *  2. the browser's best Accept-Language among params['crelish']['languages'];
 *  3. the fallback, when the browser names languages but none is offered;
 *  4. the app language when the request names none (crawlers send no Accept-Language,
 *     so search engines keep seeing the default language).
 * Addresses with a language (/fr/...) are never changed.
 */
final class BrowserLanguage
{
    public const COOKIE = 'crelish_lang';

    /**
     * Two-letter codes from an Accept-Language header, best first; "q=0" (not
     * acceptable), "*" and malformed entries are left out.
     *
     * @return string[]
     */
    public static function codes(?string $header): array
    {
        $weighted = [];
        foreach (explode(',', (string)$header) as $index => $part) {
            $pieces = explode(';', trim($part));
            $code = strtolower(substr(trim($pieces[0]), 0, 2));
            if (!preg_match('/^[a-z]{2}$/', $code)) {
                continue;
            }
            $quality = 1.0;
            foreach (array_slice($pieces, 1) as $parameter) {
                if (preg_match('/^\s*q=([0-9.]+)\s*$/', $parameter, $matches)) {
                    $quality = (float)$matches[1];
                }
            }
            if ($quality <= 0) {
                continue;
            }
            $weighted[] = [$code, $quality, $index];
        }
        usort($weighted, static fn(array $a, array $b) => [$b[1], $a[2]] <=> [$a[1], $b[2]]);
        return array_values(array_unique(array_column($weighted, 0)));
    }

    /**
     * The language "/" opens.
     *
     * @param string[] $offered the site's languages (empty: any language is offered)
     * @param array|bool|null $config params['crelish']['browserLanguage']
     */
    public static function startLanguage(array $offered, string $default, $config, ?string $remembered, ?string $acceptLanguage): string
    {
        if (empty($config)) {
            return $default;
        }
        $isOffered = static fn(?string $code) => $code !== null && $code !== '' && ($offered === [] || in_array($code, $offered, true));

        if ($isOffered($remembered)) {
            return (string)$remembered;
        }
        $wanted = self::codes($acceptLanguage);
        if ($wanted === []) {
            return $default;
        }
        foreach ($wanted as $code) {
            if ($isOffered($code)) {
                return $code;
            }
        }
        $fallback = is_array($config) ? ($config['fallback'] ?? null) : null;
        return $isOffered($fallback) ? (string)$fallback : $default;
    }

    /** params['crelish']['browserLanguage'], or null when the site has not switched it on. */
    public static function config(): array|bool|null
    {
        $config = Yii::$app->params['crelish']['browserLanguage'] ?? null;
        return empty($config) ? null : $config;
    }

    /** The language "/" opens for this request. */
    public static function forRequest(array $offered, string $default): string
    {
        $request = Yii::$app->request;
        $remembered = $request->cookies->getValue(self::COOKIE);
        return self::startLanguage($offered, $default, self::config(), is_string($remembered) ? $remembered : null, $request->headers->get('Accept-Language'));
    }

    /** Remembers the language of a page under /<lang>/ (only when the feature is on and it changed). */
    public static function remember(string $language): void
    {
        if (self::config() === null || Yii::$app->request->cookies->getValue(self::COOKIE) === $language) {
            return;
        }
        Yii::$app->response->cookies->add(new Cookie([
            'name' => self::COOKIE,
            'value' => $language,
            'expire' => time() + 365 * 86400,
            'httpOnly' => true,
            'sameSite' => Cookie::SAME_SITE_LAX,
            'secure' => Yii::$app->request->isSecureConnection,
        ]));
    }
}
