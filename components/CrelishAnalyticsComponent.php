<?php

namespace giantbits\crelish\components;

use DeviceDetector\DeviceDetector;
use Yii;
use yii\base\Component;
use yii\db\Query;
use giantbits\crelish\helpers\CrelishAnalyticsPeriod;
use giantbits\crelish\components\Analytics\UrlRedactor;
use yii\db\Expression;
use yii\helpers\ArrayHelper;

/**
 * Class CrelishAnalyticsComponent
 * @package giantbits\crelish\components
 */
class CrelishAnalyticsComponent extends Component
{
  /**
   * @var bool Whether to track analytics
   */
  public $enabled = true;

  /**
   * @var array IPs to exclude from tracking
   */
  public $excludeIps = [];

  /**
   * The PHP session key that holds the analytics session id
   */
  public const SESSION_KEY = 'analytics_session_id';

  /**
   * @var int|null Id of the page view this request recorded, for the browser confirmation
   */
  public $lastPageViewId = null;

  /**
   * @var string Session key for analytics
   */
  private $_sessionKey = self::SESSION_KEY;

  /**
   * @var string Current session ID
   */
  private $_sessionId;

  /**
   * Initialize the component
   */
  public function init()
  {
    parent::init();

    // Start a session if not already started
    if (Yii::$app->session->isActive === false) {
      Yii::$app->session->open();
    }

    // Generate or retrieve session ID
    $this->_sessionId = $this->getSessionId();
  }

  /**
   * Get or create a session ID
   * @return string
   */
  public function getSessionId()
  {
    if (!Yii::$app->session->has($this->_sessionKey)) {
      $sessionId = Yii::$app->security->generateRandomString(32);
      Yii::$app->session->set($this->_sessionKey, $sessionId);
      return $sessionId;
    }

    return Yii::$app->session->get($this->_sessionKey);
  }

  /**
   * Track a page view
   * @param array $pageData
   * @return bool
   */
  public function trackPageView($pageData)
  {
    // Don't track 404 pages
    if (Yii::$app->response->statusCode === 404) {
      return false;
    }

    // Always track, but mark bot status correctly
    $isBot = $this->isBot();

    if (!$this->enabled || $this->shouldExclude()) {
      return false;
    }

    // Get user details
    $userId = !Yii::$app->user->isGuest ? Yii::$app->user->id : null;
    $ip = Yii::$app->request->userIP;
    $userAgent = Yii::$app->request->userAgent;
    // Listed query parameters (an access token) never reach the statistics
    $referer = UrlRedactor::redact(Yii::$app->request->referrer);
    $url = UrlRedactor::redact(Yii::$app->request->absoluteUrl);

    // Update session data
    $sessionState = $this->updateSession([
      'session_id' => $this->_sessionId,
      'user_id' => $userId,
      'ip_address' => $ip,
      'user_agent' => $userAgent,
      'is_bot' => $isBot,
      'first_page_uuid' => $pageData['uuid'],
      'first_url' => $url
    ]);

    // Track the page view
    $recorded = Yii::$app->db->createCommand()->insert('analytics_page_views', [
      'page_uuid' => $pageData['uuid'],
      'page_type' => $pageData['ctype'],
      'url' => $url,
      'referer' => $referer,
      'session_id' => $this->_sessionId,
      'user_id' => $userId,
      'user_agent' => $userAgent,
      'ip_address' => $ip,
      // A page view of a suspected session (2) is suspected too
      'is_bot' => $isBot ? 1 : ($sessionState === 2 ? 2 : 0),
      'created_at' => new Expression('NOW()')
    ])->execute();

    $this->lastPageViewId = $recorded ? (int)Yii::$app->db->getLastInsertID() : null;

    return $recorded;
  }

  /**
   * Track a content element view
   * @param string $elementUuid
   * @param string $elementType
   * @param string $pageUuid
   * @return bool
   */
  public function trackElementView($elementUuid, $elementType, $pageUuid, $type = null)
  {
    if (!$this->enabled || $this->shouldExclude()) {
      return false;
    }

    $userId = !Yii::$app->user->isGuest ? Yii::$app->user->id : null;

    return Yii::$app->db->createCommand()->insert('analytics_element_views', [
      'element_uuid' => $elementUuid,
      'element_type' => $elementType,
      'page_uuid' => $pageUuid,
      'session_id' => $this->_sessionId,
      'user_id' => $userId,
      'created_at' => new Expression('NOW()'),
      'type' => $type
    ])->execute();
  }

  /**
   * Track an element event that is not tied to a page view (e.g. a short link redirect)
   *
   * Element events are only kept by the nightly aggregation when their session
   * exists, and a visitor who scans a QR code has no page view yet. So this
   * creates the session row itself, without counting a page.
   *
   * @param string $elementUuid
   * @param string $elementType
   * @param string $type event type, e.g. 'scan', 'click', 'fallback'
   * @return bool
   */
  public function trackEvent(string $elementUuid, string $elementType, string $type): bool
  {
    if (!$this->enabled || in_array(Yii::$app->request->userIP, $this->excludeIps)) {
      return false;
    }

    $db = Yii::$app->db;
    $isBot = $this->isBot();
    $userId = !Yii::$app->user->isGuest ? Yii::$app->user->id : null;

    $session = (new Query())
      ->select(['is_bot'])
      ->from('analytics_sessions')
      ->where(['session_id' => $this->_sessionId])
      ->one();

    if ($session === false) {
      $db->createCommand()->insert('analytics_sessions', [
        'session_id' => $this->_sessionId,
        'user_id' => $userId,
        'ip_address' => mb_substr((string)Yii::$app->request->userIP, 0, 45),
        'user_agent' => mb_substr((string)Yii::$app->request->userAgent, 0, 255),
        'is_bot' => $isBot ? 1 : 0,
        'first_page_uuid' => $elementUuid,
        'first_url' => mb_substr((string)UrlRedactor::redact(Yii::$app->request->absoluteUrl), 0, 255),
        'total_pages' => 0,
      ])->execute();
    } elseif ($isBot && (int)$session['is_bot'] !== 1) {
      // Also upgrades a suspected session (2): a recorded bot request is certain
      $db->createCommand()->update('analytics_sessions', ['is_bot' => 1], ['session_id' => $this->_sessionId])->execute();
    }

    return (bool)$db->createCommand()->insert('analytics_element_views', [
      'element_uuid' => $elementUuid,
      'element_type' => $elementType,
      // page_uuid is NOT NULL; the event itself is the "page" here
      'page_uuid' => $elementUuid,
      'session_id' => $this->_sessionId,
      'user_id' => $userId,
      'created_at' => new Expression('NOW()'),
      'type' => $type,
    ])->execute();
  }

  /**
   * Update session data
   * @param array $data
   * @return int The session's is_bot after the update (0 visitor, 1 bot, 2 suspected)
   */
  private function updateSession($data)
  {
    // Check if session already exists
    $session = (new Query())
      ->from('analytics_sessions')
      ->where(['session_id' => $this->_sessionId])
      ->one();

    if ($session) {
      // Update existing session
      $updateData = ['total_pages' => new Expression('total_pages + 1')];

      // If existing session wasn't marked as bot (0, or suspected 2) but current request is bot, update it
      if ((int)$session['is_bot'] !== 1 && $data['is_bot']) {
        $updateData['is_bot'] = 1;
      }

      Yii::$app->db->createCommand()->update('analytics_sessions',
        $updateData,
        ['session_id' => $this->_sessionId]
      )->execute();

      return (int)($updateData['is_bot'] ?? $session['is_bot']);
    } else {
      // Create new session
      Yii::$app->db->createCommand()->insert('analytics_sessions', $data)->execute();

      return $data['is_bot'] ? 1 : 0;
    }
  }

  /**
   * Check if the current request should be excluded
   * @return bool
   */
  private function shouldExclude()
  {
    // Exclude specific IPs
    if (in_array(Yii::$app->request->userIP, $this->excludeIps)) {
      return true;
    }

    // Exclude requests that look like static files
    $url = Yii::$app->request->url;
    $staticExtensions = ['.css', '.js', '.png', '.jpg', '.jpeg', '.gif', '.ico', '.svg', '.woff', '.woff2', '.ttf', '.eot', '.pdf', '.zip', '.txt', '.xml', '.json'];
    foreach ($staticExtensions as $ext) {
      if (stripos($url, $ext) !== false) {
        return true;
      }
    }

    // Exclude security/config file scans (common bot patterns)
    $securityPatterns = ['/.well-known/', '/env.', '/.env', '/config.', '/.git', '/apple-touch-icon', '/favicon', '/robots.txt', '/sitemap.xml'];
    foreach ($securityPatterns as $pattern) {
      if (stripos($url, $pattern) !== false) {
        return true;
      }
    }

    return false;
  }

  /**
   * Check if the current request is from a bot
   * @param string|null $userAgent Optional user agent to check
   * @return bool
   */
  public function isBot($userAgent = null)
  {
    if ($userAgent === null) {
      $userAgent = Yii::$app->request->userAgent;
    }

    // Empty or very short user agents are suspicious
    if (empty($userAgent) || strlen($userAgent) < 30) {
      return true;
    }

    // Check with DeviceDetector library
    $dd = new DeviceDetector($userAgent);
    $dd->parse();
    if ($dd->isBot()) {
      return true;
    }

    // Custom rules for edge cases DeviceDetector may miss

    // Email in user agent
    if (preg_match('/@[a-zA-Z0-9.-]+\.[a-zA-Z]{2,}/', $userAgent)) {
      return true;
    }

    // Incomplete Chrome user agents (missing Safari/537.36)
    if (strpos($userAgent, 'Chrome/') !== false &&
      strpos($userAgent, 'Safari/537.36') === false) {
      return true;
    }

    // CCleaner
    if (strpos($userAgent, 'CCleaner') !== false) {
      return true;
    }

    // Old Internet Explorer (6, 7, 8, 9)
    if (preg_match('/MSIE [6789]\.0/', $userAgent)) {
      return true;
    }

    // Check for Chrome 100.0.x.x pattern (likely spoofed)
    if (preg_match('/Chrome\/100\.0\.[0-9]+\.[0-9]+/', $userAgent)) {
      return true;
    }

    // Check for malformed Mozilla strings
    if (preg_match('/Mozilla\/5\.0(101|084|066)/', $userAgent)) {
      return true;
    }

    // Check for Mozilla/5.0 with nothing after it
    if ($userAgent === 'Mozilla/5.0' || preg_match('/^Mozilla\/[0-9]+\.[0-9]+$/', $userAgent)) {
      return true;
    }

    return false;
  }

  /**
   * Get page view statistics for a given period
   * @param string $period preset key, or 'custom' when a range is supplied
   * @param bool $excludeBots
   * @param bool $uniqueVisitors Only count unique visitors (by IP + session_id)
   * @param string|null $startDate Y-m-d, only read for a custom range
   * @param string|null $endDate Y-m-d, only read for a custom range
   * @return array
   */
  public function getPageViewStats($period = 'month', $excludeBots = true, $uniqueVisitors = false, $startDate = null, $endDate = null)
  {
    [$rangeStart, $rangeEnd, $period] = CrelishAnalyticsPeriod::resolve($period, $startDate, $endDate);
    $dateExpression = $this->getDateExpressionForRange($rangeStart, $rangeEnd);
    $startDate = $rangeStart . ' 00:00:00';
    $endDate = $rangeEnd . ' 23:59:59';

    $query = (new Query());

    if ($uniqueVisitors) {
      // For unique visitors, count distinct user_id or ip_address
      $query->select([
        'date' => $dateExpression,
        'views' => 'COUNT(DISTINCT COALESCE(user_id, ip_address))'
      ]);
    } else {
      // For total views, count all records
      $query->select([
        'date' => $dateExpression,
        'views' => 'COUNT(*)'
      ]);
    }

    $query->from('analytics_page_views');

    if ($excludeBots) {
      $query->where(['is_bot' => 0]);
    }

    // Add the date filter
    $query->andWhere(['>=', 'created_at', $startDate]);
    $query->andWhere(['<=', 'created_at', $endDate]);

    return $query->groupBy(['date'])
      ->orderBy(['date' => SORT_ASC])
      ->all();
  }

  /**
   * Get top viewed pages for a given period
   * @param string $period preset key, or 'custom' when a range is supplied
   * @param int $limit
   * @param bool $excludeBots
   * @param bool $uniqueVisitors Only count unique visitors (by IP + session_id)
   * @return array
   */
  public function getTopPages($period = 'month', $limit = 10, $excludeBots = true, $uniqueVisitors = false, $startDate = null, $endDate = null)
  {
    [$rangeStart, $rangeEnd, $period] = CrelishAnalyticsPeriod::resolve($period, $startDate, $endDate);
    $query = (new Query());
    
    if ($uniqueVisitors) {
      // For unique visitors, count distinct combinations of IP and session_id per page
      $query->select([
        'page_uuid',
        'page_type',
        'url',
        'views' => 'COUNT(DISTINCT CONCAT(ip_address, "-", session_id))'
      ]);
    } else {
      // For total views, count all records
      $query->select([
        'page_uuid',
        'page_type',
        'url',
        'views' => 'COUNT(*)'
      ]);
    }
    
    $query->from('analytics_page_views');

    if ($excludeBots) {
      $query->where(['is_bot' => 0]);
    }

    if ($period !== 'all') {
      $query->andWhere(['>=', 'created_at', $rangeStart . ' 00:00:00']);
      $query->andWhere(['<=', 'created_at', $rangeEnd . ' 23:59:59']);
    }

    return $query->groupBy(['page_uuid'])
      ->orderBy(['views' => SORT_DESC])
      ->limit($limit)
      ->all();
  }

  /**
   * Get most viewed elements
   * @param string $period preset key, or 'custom' when a range is supplied
   * @param int $limit
   * @param string|null $type Optional filter for view type (e.g., 'download', 'list', 'detail')
   * @param string|null $startDate Y-m-d, only read for a custom range
   * @param string|null $endDate Y-m-d, only read for a custom range
   * @return array
   */
  public function getTopElements($period = 'month', $limit = 10, $type = null, $startDate = null, $endDate = null)
  {
    [$rangeStart, $rangeEnd, $period] = CrelishAnalyticsPeriod::resolve($period, $startDate, $endDate);
    $query = (new Query())
      ->select([
        'element_uuid',
        'element_type',
        'type',
        'views' => 'COUNT(*)'
      ])
      ->from('analytics_element_views');

    // Base where conditions
    $conditions = [];
    
    if ($period !== 'all') {
      $conditions[] = ['>=', 'created_at', $rangeStart . ' 00:00:00'];
      $conditions[] = ['<=', 'created_at', $rangeEnd . ' 23:59:59'];
    }
    
    // Add type filter if specified
    if ($type !== null) {
      $conditions[] = ['type' => $type];
    }
    
    // Apply all conditions
    if (!empty($conditions)) {
      // If we have only one condition, apply it directly
      if (count($conditions) === 1) {
        $query->where($conditions[0]);
      } else {
        // If we have multiple conditions, use 'and' operator
        $query->where(array_shift($conditions));
        foreach ($conditions as $condition) {
          $query->andWhere($condition);
        }
      }
    }

    return $query->groupBy(['element_uuid'])
      ->orderBy(['views' => SORT_DESC])
      ->limit($limit)
      ->all();
  }

  /**
   * Get the date expression for a date range for SQL grouping.
   *
   * Granularity follows the length of the range, so a custom range groups by
   * hour, day or month depending on how much time it covers.
   *
   * @param string $startDate Y-m-d
   * @param string $endDate Y-m-d
   * @return Expression
   */
  private function getDateExpressionForRange($startDate, $endDate)
  {
    switch (CrelishAnalyticsPeriod::granularity($startDate, $endDate)) {
      case 'hour':
        return new Expression('DATE_FORMAT(created_at, "%Y-%m-%d %H:00")');
      case 'month':
        return new Expression('DATE_FORMAT(created_at, "%Y-%m")');
      default:
        return new Expression('DATE_FORMAT(created_at, "%Y-%m-%d")');
    }
  }

  /**
   * Get the start date for a given period
   * @param string $period
   * @return string
   */
  public function getPeriodStartDate($period)
  {
    switch ($period) {
      case 'day':
        return date('Y-m-d 00:00:00');
      case 'week':
        return date('Y-m-d 00:00:00', strtotime('-7 days'));
      case 'month':
        return date('Y-m-d 00:00:00', strtotime('-30 days'));
      case 'year':
        return date('Y-m-d 00:00:00', strtotime('-365 days'));
      default:
        return date('Y-m-d 00:00:00', strtotime('-30 days'));
    }
  }

  /**
   * Check if a user agent string is a bot (public method for external use)
   * @param string $userAgent
   * @return bool
   */
  public function checkIsBot($userAgent)
  {
    return $this->isBot($userAgent);
  }

  /**
   * @deprecated DeviceDetector is now instantiated per-UA in isBot(). This method returns null.
   * @return null
   */
  public function getBotDetector()
  {
    return null;
  }
}