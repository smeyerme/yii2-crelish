<?php
/**
 *
 */

namespace giantbits\crelish\components;

use yii\base\InvalidConfigException;
use yii\web\UrlRuleInterface;

/**
 *
 */
class CrelishBaseUrlRule implements UrlRuleInterface
{

    /**
   * @throws InvalidConfigException
   */
  public function parseRequest($manager, $request)
  {
    $pathInfo = $request->getPathInfo();

    // Skip Crelish admin routes and API routes
    if (str_starts_with($pathInfo, 'crelish/') || str_starts_with($pathInfo, 'api/')) {
      return false;
    }

    $langFreePath = $pathInfo;
    $langCode = '';

    if (isset(\Yii::$app->params['crelish']['langprefix']) && \Yii::$app->params['crelish']['langprefix']) {
      $pathInfoParts = explode("/", $pathInfo, 2);
      if (strlen($pathInfoParts[0]) == 2) {
        $langCode = $pathInfoParts[0];
        $langFreePath = '';
        if (count($pathInfoParts) > 1) {
          $langFreePath = $pathInfoParts[1];
        }
        // The language last visited is where "/" leads next time (only with browserLanguage on).
        if (self::isOffered($langCode) && ($request->isGet || $request->isHead)) {
          BrowserLanguage::remember($langCode);
        }
      }
    }

    if (empty($langFreePath)) {
      // If language prefix is enabled but no language is in the URL, redirect to default language
      if (isset(\Yii::$app->params['crelish']['langprefix']) && \Yii::$app->params['crelish']['langprefix'] && empty($langCode)) {
        $defaultLang = \Yii::$app->language;
        if (preg_match('/([a-z]{2})-[A-Z]{2}/', $defaultLang, $sub)) {
          $defaultLang = $sub[1];
        }
        // Sites with params.crelish.browserLanguage open "/" in the visitor's language (BrowserLanguage).
        if (BrowserLanguage::config() !== null) {
          $defaultLang = BrowserLanguage::forRequest(self::offeredLanguages(), $defaultLang);
          header('Vary: Accept-Language, Cookie');
          header('Cache-Control: private, no-cache');
        }
        header('Location: /' . $defaultLang);
        die();
      }
      
      // Set the language for the application if language code is available
      if (!empty($langCode) && self::isOffered($langCode)) {
        \Yii::$app->language = $langCode;
      }
      
      // No redirect needed, use home slug internally
      $params = array_merge($request->queryParams, [
        'pathRequested' => \Yii::$app->params['crelish']['entryPoint']['slug'],
        'language' => $langCode
      ]);
      
      return ['crelish/frontend/run', $params];
    }

    if ($langFreePath == 'crelish/' || $langFreePath == 'crelish') {
      header('Location: /crelish/dashboard/index');
      die();
    }

    if (strpos($langFreePath, '/') > 0) {
      $segments = explode('/', $langFreePath);
      $langFreePath = array_shift($segments);
      $additional = $segments;
    } else {
      $additional = [];
    }

    $params = array_merge($request->queryParams, [
      'pathRequested' => $langFreePath,
      'language' => $langCode,
      $additional
    ]);
    
    if (!empty($langCode) && self::isOffered($langCode)){
      \Yii::$app->language = $langCode;
    }

    return ['crelish/frontend/run', $params];
  }

  /**
   * Whether the project offers this language. Any other two-letter segment (scanners
   * ask for /wp) stays in the request for the frontend to answer with 404, but must not
   * become the app language: the 404 page would be translated into it.
   */
  private static function isOffered(string $langCode): bool
  {
    $languages = self::offeredLanguages();
    return empty($languages) || in_array($langCode, $languages, true);
  }

  /** @return string[] the site's languages; empty means any. */
  private static function offeredLanguages(): array
  {
    $languages = \Yii::$app->params['crelish']['languages'] ?? \Yii::$app->params['languages'] ?? [];
    return is_array($languages) ? array_values($languages) : [];
  }

  public function createUrl($manager, $route, $params): bool|string
  {

    if (str_starts_with($route, 'crelish/') && $route !== 'crelish/frontend/run') {
      return false;
    }

    if ($route != 'crelish/frontend/run') {
      return false;
    }

    $url = '';

    if (array_key_exists('language', $params) && !empty($params['languages'])) {
      $url .= $params['languages'];
    }

    if (array_key_exists('pathRequested', $params) && !empty($params['pathRequested'])) {
      if ($url != '') {
        $url .= '/';
      }

      $url .= $params['pathRequested'];
    }

    $paramsClean = $params;
    unset($params['language']);
    unset($paramsClean['pathRequested']);

    $paramsExposed = '?' . http_build_query($paramsClean);

    if(!empty($params['pathRequested'])) {
      return $params['pathRequested'] . $paramsExposed;
    }

    return $paramsExposed;
  }
  public function urlForSlug($slug, $langCode = null): string
  {
    $url = '/' . $slug;
    if (isset(\Yii::$app->params['crelish']['langprefix']) && \Yii::$app->params['crelish']['langprefix']) {
      if (empty($langCode)) {
        $langCode = \Yii::$app->language;
        if (preg_match('/([a-z]{2})-[A-Z]{2}/', $langCode, $sub)) {
          $langCode = $sub[1];
        }
      }
      $url = '/' . $langCode . $url;
    }
    return $url;
  }
}
