<?php

namespace giantbits\crelish\components\Analytics;

use Yii;

/**
 * Removes query parameters that must never reach the statistics from a URL
 * (page URL, first URL of a session, referrer, the URL sent to Google Analytics).
 *
 * A site whose links carry a secret (an access token in ?token=…) lists it:
 *
 *   'crelish' => ['analytics' => ['redactQueryParams' => ['token']]]
 *
 * Names match case-insensitively, also in array form (token[]). Other parameters,
 * their order and encoding and the fragment stay as they were. Nothing listed:
 * URLs are recorded unchanged.
 */
final class UrlRedactor
{
  /** @return string[] lower-case parameter names from the site's params */
  public static function names(): array
  {
    $names = Yii::$app->params['crelish']['analytics']['redactQueryParams'] ?? [];
    return array_values(array_filter(array_map(
      static fn($n) => strtolower(trim((string)$n)),
      is_array($names) ? $names : [$names]
    ), static fn(string $n) => $n !== ''));
  }

  public static function redact(?string $url): ?string
  {
    if ($url === null || $url === '' || !str_contains($url, '?')) {
      return $url;
    }
    $names = self::names();
    if ($names === []) {
      return $url;
    }

    $fragment = '';
    if (($hash = strpos($url, '#')) !== false) {
      $fragment = substr($url, $hash);
      $url = substr($url, 0, $hash);
    }
    [$base, $query] = explode('?', $url, 2);

    $kept = [];
    foreach (explode('&', $query) as $pair) {
      if ($pair === '') {
        continue;
      }
      $name = strtolower(rawurldecode(explode('=', $pair, 2)[0]));
      if (($bracket = strpos($name, '[')) !== false) {
        $name = substr($name, 0, $bracket);
      }
      if (!in_array($name, $names, true)) {
        $kept[] = $pair;
      }
    }

    return $base . ($kept === [] ? '' : '?' . implode('&', $kept)) . $fragment;
  }
}
