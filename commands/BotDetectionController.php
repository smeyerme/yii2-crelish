<?php

namespace giantbits\crelish\commands;

use giantbits\crelish\components\Analytics\BrowserVersions;
use giantbits\crelish\components\DatacenterIpService;
use giantbits\crelish\components\ReferrerSpamService;
use DeviceDetector\DeviceDetector;
use Yii;
use yii\console\Controller;
use yii\console\ExitCode;
use yii\helpers\Console;

class BotDetectionController extends Controller
{
  /**
   * Score thresholds for confidence levels
   * HIGH (70+): is_bot = 1, deleted by step 11 - clearly bot
   * SUSPECTED (50-69): is_bot = 2, excluded from statistics, raw data kept (sticky)
   * MEDIUM (30-69): shown by bot-detection/review
   * LOW (0-29): Keep - edge cases, possibly legitimate
   */
  const SCORE_HIGH_CONFIDENCE = 70;
  const SCORE_SUSPECTED = 50;
  const SCORE_MEDIUM_CONFIDENCE = 30;

  /**
   * States of analytics_sessions.is_bot / analytics_page_views.is_bot.
   * Statistics count only IS_BOT_NO. Suspected is sticky: a later lower or
   * missing score never lowers it (time-window signals only see the last
   * hour/day), a score >= 70 raises it to a bot, and only a human (demote)
   * sets it back to a visitor. Suspected rows are never deleted as bots.
   */
  const IS_BOT_NO = 0;
  const IS_BOT_YES = 1;
  const IS_BOT_SUSPECTED = 2;

  /**
   * Score contributions for different detection methods
   */
  const SCORE_SPAM_REFERRER = 50;     // Known spam referrer domain
  const SCORE_KNOWN_BOT = 50;         // DeviceDetector library match
  const SCORE_OUTDATED_BROWSER = 35;  // Old browser/OS version
  const SCORE_DATACENTER_IP = 35;     // From cloud provider
  const SCORE_ROBOTIC_TIMING = 40;    // Consistent timing patterns
  const SCORE_HIGH_VOLUME = 35;       // Excessive requests
  const SCORE_SEQUENTIAL_CRAWL = 40;  // Sequential pagination
  const SCORE_SYSTEMATIC_CRAWL = 35;  // High URL diversity
  const SCORE_IP_VOLUME_ANOMALY = 30; // Many sessions from same IP
  const SCORE_SINGLE_PAGE_SESSION = 20; // Session with only 1 page view
  const SCORE_BROWSER_UNCONFIRMED = 50; // No browser ever confirmed a page (suspected, never deleted by itself)
  const SCORE_NETWORK_SUSPECTED = 50;   // From a network that sends crawlers (suspected, never deleted by itself)

  /**
   * @var DatacenterIpService|null Datacenter IP detection service
   */
  protected ?DatacenterIpService $_datacenterIpService = null;

  /**
   * @var ReferrerSpamService|null Spam referrer detection service
   */
  protected ?ReferrerSpamService $_referrerSpamService = null;

  /**
   * @var int Number of records to process in each batch
   */
  public $batchSize = 1000;

  /**
   * @var int Only score sessions created within the last N days.
   *
   * Scoring is cumulative and persisted (bot_score/is_bot), so sessions older
   * than this window have already been evaluated by previous runs. Without a
   * window the nightly run re-scores the entire history every night, which
   * grows without bound and eventually exhausts memory.
   *
   * Set to 0 to disable the window and scan all sessions (not recommended on
   * large datasets - use only for a one-off backfill with a raised
   * memory_limit).
   */
  public $days = 30;

  /**
   * @var bool Whether to run in dry-run mode (no updates)
   */
  public $dryRun = false;

  /**
   * @var string|null Day (Y-m-d) the current browser versions are computed for;
   * null means today. Lets tests pin the date.
   */
  public ?string $today = null;

  /**
   * @var array Session scores being calculated (session_id => ['score' => int, 'reasons' => []])
   */
  protected array $sessionScores = [];

  /**
   * @var array Configurable thresholds for bot detection
   */
  protected $thresholds = [
    // Volume-based thresholds
    'session_requests_per_hour' => 500,
    'session_requests_per_day' => 2000,
    'ip_requests_per_hour' => 1000,
    'ip_requests_per_day' => 5000,

    // Timing-based thresholds
    'min_human_interval_seconds' => 1,
    'max_requests_per_minute' => 30,
    'consistent_interval_threshold' => 2, // Standard deviation

    // Pattern-based thresholds
    'url_diversity_threshold' => 0.95, // 95% unique URLs = bot
    'sequential_page_threshold' => 5,
    'min_requests_for_pattern_detection' => 50,

    // Browser version thresholds
    'min_chrome_version' => 100,
    'min_firefox_version' => 100,
    'min_safari_version' => 600,
    'min_ios_version' => 16,
    'min_android_version' => 10,

    // Path to GeoLite2-ASN.mmdb for ASN-based datacenter detection
    // Set this to enable ASN lookups (requires geoip2/geoip2 package)
    'asn_database_path' => null,

    // Browser confirmation as a rule: sessions created since this time (Y-m-d H:i:s)
    // that no browser confirmed become suspected. Null = rule off. Set it only on a
    // site with browserConfirmation enabled, to the time it was switched on.
    'browser_confirmation_since' => null,
    // Minutes a session gets to confirm before it is judged
    'browser_confirmation_grace_minutes' => 30,
  ];

  /**
   * Define command options
   */
  public function options($actionID)
  {
    return array_merge(parent::options($actionID), [
      'batchSize',
      'dryRun',
      'days',
    ]);
  }

  /**
   * Define option aliases
   */
  public function optionAliases()
  {
    return array_merge(parent::optionAliases(), [
      'b' => 'batchSize',
      'd' => 'dryRun',
    ]);
  }

  /**
   * Main entry point - runs all detection methods with confidence scoring
   */
  public function actionIndex()
  {
    $this->stdout("Starting confidence-based bot detection process...\n", Console::FG_GREEN);
    $this->stdout(sprintf(
      "Thresholds: HIGH >= %d (delete), SUSPECTED >= %d (excluded from statistics, kept), MEDIUM >= %d (review), LOW < %d (keep)\n",
      self::SCORE_HIGH_CONFIDENCE,
      self::SCORE_SUSPECTED,
      self::SCORE_MEDIUM_CONFIDENCE,
      self::SCORE_MEDIUM_CONFIDENCE
    ), Console::FG_YELLOW);

    $this->stdout(
      (int)$this->days > 0
        ? sprintf("Scoring window: sessions from the last %d days\n", (int)$this->days)
        : "Scoring window: disabled - scanning all sessions\n",
      Console::FG_YELLOW
    );

    if ($this->dryRun) {
      $this->stdout("Running in DRY RUN mode - no changes will be made\n", Console::FG_YELLOW);
    }

    // Load custom thresholds if available
    $this->loadCustomThresholds();

    // Reset session scores
    $this->sessionScores = [];

    // Phase 1: Collect scores from all detection methods
    // 1. Orphan sessions (sessions with no page views - definitely garbage)
    $this->stdout("\n[1/12] Detecting orphan sessions...\n", Console::FG_CYAN);
    $this->scoreOrphanSessions();

    // 2. Spam referrer detection
    $this->stdout("\n[2/12] Detecting spam referrers...\n", Console::FG_CYAN);
    $this->scoreSpamReferrers();

    // 3. User agent based detection (known bots + outdated browsers)
    $this->stdout("\n[3/12] Processing user agent-based detection...\n", Console::FG_CYAN);
    $this->scoreUserAgents();

    // 4. Volume-based anomaly detection
    $this->stdout("\n[4/12] Detecting high-volume anomalies...\n", Console::FG_CYAN);
    $this->scoreVolumeAnomalies();

    // 5. Timing pattern detection
    $this->stdout("\n[5/12] Analyzing timing patterns...\n", Console::FG_CYAN);
    $this->scoreTimingPatterns();

    // 6. Crawling pattern detection
    $this->stdout("\n[6/12] Detecting crawling patterns...\n", Console::FG_CYAN);
    $this->scoreCrawlingPatterns();

    // 7. Single-page session detection
    $this->stdout("\n[7/12] Scoring single-page sessions...\n", Console::FG_CYAN);
    $this->scoreSinglePageSessions();

    // 8. Datacenter IP detection
    if ($this->thresholds['enable_datacenter_ip_detection'] ?? true) {
      $this->stdout("\n[8/12] Detecting datacenter IPs...\n", Console::FG_CYAN);
      $this->scoreDatacenterIps();
    } else {
      $this->stdout("\n[8/12] Datacenter IP detection disabled, skipping...\n", Console::FG_YELLOW);
    }

    // 9. Browser confirmation
    $this->stdout("\n[9/12] Scoring sessions no browser confirmed...\n", Console::FG_CYAN);
    $this->scoreUnconfirmedSessions();

    // Phase 2: Apply combination bonuses
    $this->stdout("\n[10/12] Applying combination bonuses...\n", Console::FG_CYAN);
    $this->applyComboBoosts();
    $this->capSuspicionOnlyScores();

    // Phase 3: Commit scores to database
    $this->stdout("\n[11/12] Committing confidence scores...\n", Console::FG_CYAN);
    $this->commitScores();

    // Phase 4: Delete only HIGH confidence bots
    $this->stdout("\n[12/12] Deleting high-confidence bot traffic...\n", Console::FG_CYAN);
    $this->deleteHighConfidenceBots();

    // Show summary
    $this->showDetectionSummary();

    return ExitCode::OK;
  }

  /**
   * Load custom thresholds from config file if exists
   */
  protected function loadCustomThresholds()
  {
    $configFile = Yii::getAlias('@app/config/bot-detection-thresholds.php');
    if (file_exists($configFile)) {
      $customThresholds = require $configFile;
      $this->thresholds = array_merge($this->thresholds, $customThresholds);
      $this->stdout("Loaded custom thresholds from config file\n", Console::FG_YELLOW);
    }
  }

  /**
   * Score sessions with no page views (orphan sessions)
   * These are completely useless and should always be deleted
   */
  protected function scoreOrphanSessions(): void
  {
    $db = Yii::$app->db;
    $scored = 0;

    $this->stdout("Finding sessions without page views...\n");

    // Find sessions that have zero page views, in batches so a large backlog
    // cannot exhaust memory. A correlated COUNT is used rather than NOT EXISTS
    // because MariaDB materialises the NOT EXISTS subquery once per batch
    // (~600k rows); the correlated form resolves as a covering index lookup.
    $lastId = '';
    do {
      $orphanSessions = $db->createCommand("
        SELECT s.session_id
        FROM analytics_sessions s
        WHERE " . $this->candidateSql('s.is_bot') . "
          AND s.session_id > :lastId" . $this->sessionWindowSql('s') . "
          AND (
            SELECT COUNT(*) FROM analytics_page_views pv WHERE pv.session_id = s.session_id
          ) = 0
        ORDER BY s.session_id
        LIMIT :limit
      ")
        ->bindValue(':lastId', $lastId)
        ->bindValue(':limit', $this->batchSize)
        ->queryColumn();

      foreach ($orphanSessions as $sessionId) {
        // Give maximum score - these are definitely garbage
        $this->addScore($sessionId, 100, 'no_page_views');
        $scored++;
        $lastId = $sessionId;
      }
    } while (count($orphanSessions) == $this->batchSize);

    $this->stdout(sprintf("Orphan session scoring: %d sessions scored (100 each)\n", $scored), Console::FG_YELLOW);
  }

  /**
   * Add score to a session
   *
   * @param string $sessionId Session ID
   * @param int $score Score to add
   * @param string $reason Reason for the score
   */
  protected function addScore(string $sessionId, int $score, string $reason): void
  {
    if (!isset($this->sessionScores[$sessionId])) {
      $this->sessionScores[$sessionId] = [
        'score' => 0,
        'reasons' => [],
      ];
    }

    $this->sessionScores[$sessionId]['score'] += $score;
    $this->sessionScores[$sessionId]['reasons'][] = $reason;
  }

  /**
   * Get confidence level from score
   */
  protected function getConfidenceLevel(int $score): string
  {
    if ($score >= self::SCORE_HIGH_CONFIDENCE) {
      return 'high';
    } elseif ($score >= self::SCORE_MEDIUM_CONFIDENCE) {
      return 'medium';
    }
    return 'low';
  }

  /**
   * SQL condition selecting scoring candidates: visitors and suspected rows.
   * Suspected rows are scored again on every run so they can become bots.
   *
   * @param string $column Qualified is_bot column, e.g. 's.is_bot'
   */
  protected function candidateSql(string $column): string
  {
    return sprintf('%s IN (%d, %d)', $column, self::IS_BOT_NO, self::IS_BOT_SUSPECTED);
  }

  /**
   * is_bot state a committed score leads to
   */
  protected function botStateForScore(int $score): int
  {
    if ($score >= self::SCORE_HIGH_CONFIDENCE) {
      return self::IS_BOT_YES;
    }

    return $score >= self::SCORE_SUSPECTED ? self::IS_BOT_SUSPECTED : self::IS_BOT_NO;
  }

  /**
   * SQL fragment restricting a sessions query to the configured time window.
   *
   * @param string $alias Table alias used for analytics_sessions in the query
   * @return string Empty string when the window is disabled ($days = 0)
   */
  protected function sessionWindowSql(string $alias = 's'): string
  {
    $days = (int)$this->days;
    if ($days <= 0) {
      return '';
    }

    return sprintf(' AND %s.created_at >= DATE_SUB(NOW(), INTERVAL %d DAY)', $alias, $days);
  }

  /**
   * Score sessions with spam referrer domains
   */
  protected function scoreSpamReferrers(): void
  {
    $db = Yii::$app->db;
    $scored = 0;
    $spamDomainCounts = [];

    $service = $this->getReferrerSpamService();

    $this->stdout("Loading spam referrer list...\n");
    $domainCount = $service->refreshCache();
    $this->stdout(sprintf("Loaded %d spam domains\n", $domainCount));

    // Keyset pagination on pv.id: OFFSET pagination degrades quadratically on a
    // table this size and is not deterministic without an ORDER BY.
    $lastId = 0;
    do {
      $records = $db->createCommand("
        SELECT pv.id, s.session_id, pv.referer
        FROM analytics_sessions s
        INNER JOIN analytics_page_views pv ON s.session_id = pv.session_id
        WHERE " . $this->candidateSql('s.is_bot') . "
          AND pv.id > :lastId
          AND pv.referer IS NOT NULL AND pv.referer != ''" . $this->sessionWindowSql('s') . "
        ORDER BY pv.id
        LIMIT :limit
      ")
        ->bindValue(':lastId', $lastId)
        ->bindValue(':limit', $this->batchSize)
        ->queryAll();

      if (empty($records)) {
        break;
      }

      foreach ($records as $record) {
        $lastId = $record['id'];
        $hostname = parse_url($record['referer'], PHP_URL_HOST);
        if (empty($hostname)) {
          continue;
        }

        $hostname = strtolower($hostname);
        $hostname = preg_replace('/^www\./', '', $hostname);

        if ($service->isSpammer($hostname)) {
          $this->addScore($record['session_id'], self::SCORE_SPAM_REFERRER, 'spam_referrer:' . $hostname);
          $scored++;

          if (!isset($spamDomainCounts[$hostname])) {
            $spamDomainCounts[$hostname] = 0;
          }
          $spamDomainCounts[$hostname]++;
        }
      }
    } while (count($records) == $this->batchSize);

    if (!empty($spamDomainCounts)) {
      arsort($spamDomainCounts);
      $this->stdout("\nTop spam referrer domains:\n");
      foreach (array_slice($spamDomainCounts, 0, 10) as $domain => $count) {
        $this->stdout(sprintf("  %s: %d sessions\n", $domain, $count));
      }
    }

    $this->stdout(sprintf("\nSpam referrer scoring: %d sessions scored\n", $scored), Console::FG_YELLOW);
  }

  /**
   * Score sessions based on user agent analysis
   */
  protected function scoreUserAgents(): void
  {
    $db = Yii::$app->db;

    $totalProcessed = 0;
    $knownBots = 0;
    $deadBrowsers = 0;
    $outdatedBrowsers = 0;
    $lastId = '';

    do {
      $records = $db->createCommand("
        SELECT session_id, user_agent
        FROM analytics_sessions s
        WHERE " . $this->candidateSql('is_bot') . " AND (bot_score IS NULL OR bot_score < :threshold)
          AND session_id > :lastId" . $this->sessionWindowSql('s') . "
        ORDER BY session_id
        LIMIT :limit
      ")
        ->bindValue(':threshold', self::SCORE_HIGH_CONFIDENCE)
        ->bindValue(':lastId', $lastId)
        ->bindValue(':limit', $this->batchSize)
        ->queryAll();

      if (empty($records)) {
        break;
      }

      foreach ($records as $record) {
        $lastId = $record['session_id'];
        $userAgent = $record['user_agent'] ?? '';

        // Parse user agent with DeviceDetector
        $dd = new DeviceDetector($userAgent);
        $dd->parse();

        // Check for known bot via DeviceDetector
        if ($dd->isBot()) {
          $this->addScore($record['session_id'], self::SCORE_KNOWN_BOT, 'known_bot');
          $knownBots++;
        }

        // Check for completely dead browsers (hard cutoff - always 50 points)
        if ($this->hasDeadBrowser($userAgent, $dd)) {
          $this->addScore($record['session_id'], 50, 'dead_browser');
          $deadBrowsers++;
        } else {
          // Calculate age-based score for outdated but not dead browsers.
          // One unparseable user agent must never abort the nightly run.
          try {
            $ageScore = $this->getBrowserAgeScore($userAgent, $dd);
          } catch (\Throwable $e) {
            Yii::warning("Browser age scoring failed for session {$record['session_id']}: " . $e->getMessage(), __METHOD__);
            $ageScore = 0;
          }
          if ($ageScore > 0) {
            $this->addScore($record['session_id'], $ageScore, 'outdated_browser:' . $ageScore);
            $outdatedBrowsers++;
          }
        }

        // Check for custom bot patterns
        if ($this->hasCustomBotPattern($userAgent)) {
          $this->addScore($record['session_id'], self::SCORE_KNOWN_BOT, 'custom_bot_pattern');
          $knownBots++;
        }
      }

      $totalProcessed += count($records);

      $this->stdout(sprintf("Processed %d sessions...\n", $totalProcessed));

    } while (count($records) == $this->batchSize);

    $this->stdout(sprintf(
      "User agent analysis: %d sessions, %d known bots, %d dead browsers, %d outdated browsers\n",
      $totalProcessed, $knownBots, $deadBrowsers, $outdatedBrowsers
    ), Console::FG_YELLOW);
  }

  /**
   * Check for custom bot patterns in user agent
   */
  protected function hasCustomBotPattern(string $userAgent): bool
  {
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

    // Any old IE
    if (preg_match('/MSIE (?:[67]\.|8\.0|9\.0)/', $userAgent)) {
      return true;
    }

    // iOS 13.2.3 - Well-known bot fingerprint (exact version from 2019)
    // This specific version appears disproportionately often in bot traffic
    if (strpos($userAgent, 'iPhone OS 13_2_3') !== false) {
      return true;
    }

    // Sec-CH-UA format being used as User-Agent (bot misconfiguration)
    // Real browsers send this as a header, not in the UA string
    // Pattern: starts with "Brand";v="version" format
    if (preg_match('/^"[^"]+";v="\d+"/', $userAgent)) {
      return true;
    }

    // HeadlessChrome - automated browser
    if (strpos($userAgent, 'HeadlessChrome') !== false) {
      return true;
    }

    // PhantomJS - headless browser often used for scraping
    if (strpos($userAgent, 'PhantomJS') !== false) {
      return true;
    }

    // Puppeteer default UA contains "HeadlessChrome" but some modify it
    // Check for puppeteer-specific patterns
    if (preg_match('/Chrome\/\d+\.\d+\.\d+\.\d+ Safari\/537\.36$/', $userAgent) &&
      strpos($userAgent, 'Mozilla/5.0') === 0 &&
      strpos($userAgent, 'AppleWebKit') !== false &&
      strpos($userAgent, '(') === false) {
      // Suspiciously clean UA without OS info
      return true;
    }

    // Monitoring/uptime agents that pollute analytics
    $monitoringAgents = [
      'UptimeRobot',
      'Pingdom',
      'StatusCake',
      'Site24x7',
      'Datadog',
      'NewRelicPinger',
      'GTmetrix',
      'NodePing',
      'Better Uptime',
      'Freshping',
      'Checkly',
      'Oh Dear',
    ];
    foreach ($monitoringAgents as $agent) {
      if (stripos($userAgent, $agent) !== false) {
        return true;
      }
    }

    return false;
  }

  /**
   * Score sessions based on volume anomalies
   */
  protected function scoreVolumeAnomalies(): void
  {
    $db = Yii::$app->db;
    $scored = 0;

    // Check hourly volumes
    $this->stdout("Checking hourly request volumes...\n");
    $hourlyAnomalies = $db->createCommand("
      SELECT s.session_id, COUNT(*) as request_count
      FROM analytics_sessions s
      JOIN analytics_page_views pv ON s.session_id = pv.session_id
      WHERE " . $this->candidateSql('s.is_bot') . "
        AND pv.created_at >= DATE_SUB(NOW(), INTERVAL 1 HOUR)
      GROUP BY s.session_id
      HAVING request_count > :threshold
    ")
      ->bindValue(':threshold', $this->thresholds['session_requests_per_hour'])
      ->queryAll();

    foreach ($hourlyAnomalies as $anomaly) {
      $this->addScore($anomaly['session_id'], self::SCORE_HIGH_VOLUME, 'high_volume_hourly');
      $scored++;
    }

    // Check daily volumes
    $this->stdout("Checking daily request volumes...\n");
    $dailyAnomalies = $db->createCommand("
      SELECT s.session_id, COUNT(*) as request_count
      FROM analytics_sessions s
      JOIN analytics_page_views pv ON s.session_id = pv.session_id
      WHERE " . $this->candidateSql('s.is_bot') . "
        AND pv.created_at >= DATE_SUB(NOW(), INTERVAL 1 DAY)
      GROUP BY s.session_id
      HAVING request_count > :threshold
    ")
      ->bindValue(':threshold', $this->thresholds['session_requests_per_day'])
      ->queryAll();

    foreach ($dailyAnomalies as $anomaly) {
      $this->addScore($anomaly['session_id'], self::SCORE_HIGH_VOLUME, 'high_volume_daily');
      $scored++;
    }

    // Check URL diversity (systematic crawlers)
    $this->stdout("Checking URL diversity patterns...\n");
    $crawlers = $db->createCommand("
      SELECT s.session_id, COUNT(*) as total_requests,
        COUNT(DISTINCT pv.url) / COUNT(*) as url_diversity
      FROM analytics_sessions s
      JOIN analytics_page_views pv ON s.session_id = pv.session_id
      WHERE " . $this->candidateSql('s.is_bot') . "
        AND pv.created_at >= DATE_SUB(NOW(), INTERVAL 1 DAY)
      GROUP BY s.session_id
      HAVING total_requests > :min_requests
        AND url_diversity > :diversity_threshold
    ")
      ->bindValue(':min_requests', $this->thresholds['min_requests_for_pattern_detection'])
      ->bindValue(':diversity_threshold', $this->thresholds['url_diversity_threshold'])
      ->queryAll();

    foreach ($crawlers as $crawler) {
      $this->addScore($crawler['session_id'], self::SCORE_SYSTEMATIC_CRAWL, 'systematic_crawler');
      $scored++;
    }

    // Check IP-based volume
    $this->stdout("Checking IP-based request volumes...\n");
    $ipAnomalies = $db->createCommand("
      SELECT s.ip_address, COUNT(DISTINCT s.session_id) as session_count
      FROM analytics_sessions s
      JOIN analytics_page_views pv ON s.session_id = pv.session_id
      WHERE " . $this->candidateSql('s.is_bot') . "
        AND s.ip_address IS NOT NULL AND s.ip_address != ''
        AND pv.created_at >= DATE_SUB(NOW(), INTERVAL 1 DAY)
      GROUP BY s.ip_address
      HAVING session_count > :max_sessions
    ")
      ->bindValue(':max_sessions', $this->thresholds['max_sessions_per_ip'] ?? 10)
      ->queryAll();

    foreach ($ipAnomalies as $anomaly) {
      // Get all sessions from this IP
      $sessions = $db->createCommand("
        SELECT session_id FROM analytics_sessions
        WHERE ip_address = :ip AND " . $this->candidateSql('is_bot') . $this->sessionWindowSql('analytics_sessions') . "
      ")
        ->bindValue(':ip', $anomaly['ip_address'])
        ->queryColumn();

      foreach ($sessions as $sessionId) {
        $this->addScore($sessionId, self::SCORE_IP_VOLUME_ANOMALY, 'ip_volume_anomaly');
        $scored++;
      }
    }

    $this->stdout(sprintf("Volume scoring: %d sessions scored\n", $scored), Console::FG_YELLOW);
  }

  /**
   * Score sessions based on timing patterns
   */
  protected function scoreTimingPatterns(): void
  {
    $db = Yii::$app->db;
    $scored = 0;

    $timingAnomalies = $db->createCommand("
      SELECT session_id, AVG(time_diff) as avg_interval,
        STDDEV(time_diff) as stddev_interval, COUNT(*) as interval_count
      FROM (
        SELECT pv.session_id,
          TIMESTAMPDIFF(SECOND,
            LAG(pv.created_at) OVER (PARTITION BY pv.session_id ORDER BY pv.created_at),
            pv.created_at
          ) as time_diff
        FROM analytics_page_views pv
        INNER JOIN analytics_sessions s ON pv.session_id = s.session_id
        WHERE pv.created_at >= DATE_SUB(NOW(), INTERVAL 1 DAY)
          AND " . $this->candidateSql('s.is_bot') . "
      ) as intervals
      WHERE time_diff IS NOT NULL AND time_diff < 300
      GROUP BY session_id
      HAVING interval_count > 20
        AND avg_interval < :max_interval
        AND stddev_interval < :consistency_threshold
    ")
      ->bindValue(':max_interval', 10)
      ->bindValue(':consistency_threshold', $this->thresholds['consistent_interval_threshold'])
      ->queryAll();

    foreach ($timingAnomalies as $anomaly) {
      $this->addScore($anomaly['session_id'], self::SCORE_ROBOTIC_TIMING, 'robotic_timing');
      $scored++;
      $this->stdout(sprintf(
        "  Robotic timing: session %s, avg %.2fs (stddev: %.2f)\n",
        substr($anomaly['session_id'], 0, 8),
        $anomaly['avg_interval'],
        $anomaly['stddev_interval']
      ));
    }

    $this->stdout(sprintf("Timing scoring: %d sessions scored\n", $scored), Console::FG_YELLOW);
  }

  /**
   * Score sessions based on crawling patterns
   */
  protected function scoreCrawlingPatterns(): void
  {
    $db = Yii::$app->db;
    $scored = 0;

    $paginationCrawlers = $db->createCommand("
      SELECT pv.session_id,
        GROUP_CONCAT(DISTINCT pv.url ORDER BY pv.created_at) as url_sequence
      FROM analytics_page_views pv
      INNER JOIN analytics_sessions s ON pv.session_id = s.session_id
      WHERE " . $this->candidateSql('s.is_bot') . "
        AND pv.created_at >= DATE_SUB(NOW(), INTERVAL 1 DAY)
        AND (pv.url LIKE '%page=%' OR pv.url LIKE '%/page/%' OR pv.url LIKE '%&p=%')
      GROUP BY pv.session_id
      HAVING COUNT(*) > :threshold
    ")
      ->bindValue(':threshold', $this->thresholds['sequential_page_threshold'])
      ->queryAll();

    foreach ($paginationCrawlers as $crawler) {
      if ($this->hasSequentialPattern($crawler['url_sequence'])) {
        $this->addScore($crawler['session_id'], self::SCORE_SEQUENTIAL_CRAWL, 'sequential_crawler');
        $scored++;
      }
    }

    $this->stdout(sprintf("Crawling pattern scoring: %d sessions scored\n", $scored), Console::FG_YELLOW);
  }

  /**
   * Score sessions with only a single page view
   * Single-page sessions are a weak signal on their own but combine with other signals
   * to push suspicious sessions over confidence thresholds
   */
  protected function scoreSinglePageSessions(): void
  {
    $db = Yii::$app->db;
    $scored = 0;

    // Find sessions with exactly 1 page view that aren't already marked as bots.
    //
    // Processed in keyset batches and restricted to the configured time window.
    // Previously this loaded every non-bot session in the database into a single
    // PHP array; once the table passed a few hundred thousand rows that exhausted
    // memory_limit and aborted the whole nightly run before aggregation.
    $lastId = '';
    do {
      $singlePageSessions = $db->createCommand("
        SELECT s.session_id
        FROM analytics_sessions s
        WHERE " . $this->candidateSql('s.is_bot') . "
          AND s.session_id > :lastId" . $this->sessionWindowSql('s') . "
          AND (
            SELECT COUNT(*) FROM analytics_page_views pv WHERE pv.session_id = s.session_id
          ) = 1
        ORDER BY s.session_id
        LIMIT :limit
      ")
        ->bindValue(':lastId', $lastId)
        ->bindValue(':limit', $this->batchSize)
        ->queryColumn();

      foreach ($singlePageSessions as $sessionId) {
        $this->addScore($sessionId, self::SCORE_SINGLE_PAGE_SESSION, 'single_page_session');
        $scored++;
        $lastId = $sessionId;
      }
    } while (count($singlePageSessions) == $this->batchSize);

    $this->stdout(sprintf("Single-page session scoring: %d sessions scored (+%d points each)\n",
      $scored, self::SCORE_SINGLE_PAGE_SESSION), Console::FG_YELLOW);
  }

  /**
   * Score sessions no browser confirmed (browser_confirmation_since set)
   *
   * With the browser confirmation on, every page a browser shows reports back
   * and stamps confirmed_at on its session; clients that never run the page's
   * script (most scrapers, including residential-proxy ones no IP rule catches)
   * leave it empty. Such a session gets SCORE_BROWSER_UNCONFIRMED, which makes
   * it suspected: excluded from the statistics, raw data kept. It never leads
   * to a deletion by itself (capUnconfirmedScores()).
   */
  protected function scoreUnconfirmedSessions(): void
  {
    $since = $this->thresholds['browser_confirmation_since'] ?? null;
    if (empty($since)) {
      $this->stdout("Browser confirmation rule: off (set browser_confirmation_since to enable)\n", Console::FG_YELLOW);
      return;
    }
    if (strtotime((string)$since) === false) {
      $this->stdout("Browser confirmation rule: NOT RUNNING, browser_confirmation_since is no date: $since\n", Console::FG_RED);
      return;
    }
    if (!$this->hasColumn('analytics_sessions', 'confirmed_at')) {
      $this->stdout("Browser confirmation rule: NOT RUNNING, analytics_sessions has no confirmed_at\n", Console::FG_RED);
      return;
    }

    $db = Yii::$app->db;
    $grace = max(0, (int)($this->thresholds['browser_confirmation_grace_minutes'] ?? 30));
    $scored = 0;
    $lastId = '';

    do {
      $sessions = $db->createCommand("
        SELECT s.session_id
        FROM analytics_sessions s
        WHERE " . $this->candidateSql('s.is_bot') . "
          AND s.session_id > :lastId" . $this->sessionWindowSql('s') . "
          AND s.confirmed_at IS NULL
          AND s.created_at >= :since
          AND s.created_at < DATE_SUB(NOW(), INTERVAL :grace MINUTE)
        ORDER BY s.session_id
        LIMIT :limit
      ")
        ->bindValue(':lastId', $lastId)
        ->bindValue(':since', date('Y-m-d H:i:s', strtotime((string)$since)))
        ->bindValue(':grace', $grace)
        ->bindValue(':limit', $this->batchSize)
        ->queryColumn();

      foreach ($sessions as $sessionId) {
        $this->addScore($sessionId, self::SCORE_BROWSER_UNCONFIRMED, 'browser_unconfirmed');
        $scored++;
        $lastId = $sessionId;
      }
    } while (count($sessions) == $this->batchSize);

    $this->stdout(sprintf("Browser confirmation rule (sessions since %s, %d minutes to confirm): %d sessions scored (+%d points each)\n",
      $since, $grace, $scored, self::SCORE_BROWSER_UNCONFIRMED), Console::FG_YELLOW);
  }

  /**
   * A missing confirmation or a suspected network makes a session suspected,
   * never a deleted bot: a session that reaches the bot threshold only through
   * them stays just below.
   */
  protected function capSuspicionOnlyScores(): void
  {
    foreach ($this->sessionScores as &$data) {
      $points = 0;
      foreach ($data['reasons'] as $reason) {
        if ($reason === 'browser_unconfirmed') {
          $points += self::SCORE_BROWSER_UNCONFIRMED;
        } elseif (str_starts_with($reason, 'network_suspected:')) {
          $points += self::SCORE_NETWORK_SUSPECTED;
        }
      }
      if ($points > 0
        && $data['score'] >= self::SCORE_HIGH_CONFIDENCE
        && $data['score'] - $points < self::SCORE_HIGH_CONFIDENCE) {
        $data['score'] = self::SCORE_HIGH_CONFIDENCE - 1;
      }
    }
    unset($data);
  }

  /**
   * Score sessions from datacenter IPs
   */
  protected function scoreDatacenterIps(): void
  {
    $db = Yii::$app->db;
    $scored = 0;
    $providerCounts = [];

    $service = $this->getDatacenterIpService();

    $this->stdout("Loading datacenter IP ranges...\n");
    $rangeCount = $service->refreshCache();
    $this->stdout(sprintf("Loaded %d IP ranges\n", $rangeCount));

    if ($service->asnAvailable()) {
      $this->stdout("ASN-based detection: enabled\n", Console::FG_GREEN);
    } elseif ($service->asnDatabasePath !== null) {
      $this->stdout("ASN-based detection: NOT RUNNING, geoip2/geoip2 is not installed\n", Console::FG_RED);
    } else {
      $this->stdout("ASN-based detection: disabled (set asn_database_path in config to enable)\n", Console::FG_YELLOW);
    }

    $lastId = '';
    $totalChecked = 0;

    do {
      $sessions = $db->createCommand("
        SELECT s.session_id, s.ip_address
        FROM analytics_sessions s
        WHERE " . $this->candidateSql('s.is_bot') . "
          AND s.session_id > :lastId
          AND s.ip_address IS NOT NULL AND s.ip_address != ''" . $this->sessionWindowSql('s') . "
        ORDER BY s.session_id
        LIMIT :limit
      ")
        ->bindValue(':lastId', $lastId)
        ->bindValue(':limit', $this->batchSize)
        ->queryAll();

      if (empty($sessions)) {
        break;
      }

      foreach ($sessions as $session) {
        $lastId = $session['session_id'];
        $datacenterInfo = $service->isDatacenterIp($session['ip_address']);

        if ($datacenterInfo !== false) {
          $provider = $datacenterInfo['provider'];

          if (!isset($providerCounts[$provider])) {
            $providerCounts[$provider] = 0;
          }
          $providerCounts[$provider]++;

          if (!empty($datacenterInfo['suspected_only'])) {
            $this->addScore($session['session_id'], self::SCORE_NETWORK_SUSPECTED, 'network_suspected:' . $provider);
          } else {
            $this->addScore($session['session_id'], self::SCORE_DATACENTER_IP, 'datacenter_ip:' . $provider);
          }
          $scored++;
        }
      }

      $totalChecked += count($sessions);

    } while (count($sessions) == $this->batchSize);

    if (!empty($providerCounts)) {
      arsort($providerCounts);
      $this->stdout("\nDatacenter providers detected:\n");
      foreach (array_slice($providerCounts, 0, 10) as $provider => $count) {
        $this->stdout(sprintf("  %s: %d sessions\n", $provider, $count));
      }
    }

    $this->stdout(sprintf("\nDatacenter IP scoring: %d sessions scored\n", $scored), Console::FG_YELLOW);
  }

  /**
   * Apply combination bonuses for multiple signals
   * Certain combinations are much stronger indicators than individual signals
   * Uses exclusive logic - only the highest applicable combo is applied
   */
  protected function applyComboBoosts(): void
  {
    $boosted = 0;

    $behaviorSignals = [
      'high_volume_hourly', 'high_volume_daily',
      'robotic_timing', 'sequential_crawler',
      'systematic_crawler', 'ip_volume_anomaly',
    ];

    foreach ($this->sessionScores as $sessionId => &$data) {
      $reasons = $data['reasons'];
      $originalScore = $data['score'];

      // Check for datacenter IP
      $hasDatacenter = false;
      foreach ($reasons as $reason) {
        if (str_contains($reason, 'datacenter_ip')) {
          $hasDatacenter = true;
          break;
        }
      }

      // Check for spam referrer
      $hasSpamReferrer = count(array_filter($reasons, fn($r) => str_starts_with($r, 'spam_referrer'))) > 0;

      // Check for outdated browser (now includes score suffix like "outdated_browser:30")
      $hasOutdated = in_array('dead_browser', $reasons) ||
        count(array_filter($reasons, fn($r) => str_starts_with($r, 'outdated_browser'))) > 0;
      $hasBehavior = count(array_intersect($reasons, $behaviorSignals)) > 0 || $hasSpamReferrer;
      $hasKnownBot = in_array('known_bot', $reasons);
      $hasCustomBot = in_array('custom_bot_pattern', $reasons);
      $hasSinglePage = in_array('single_page_session', $reasons);

      // Apply ONE combo bonus (highest priority first)
      $comboApplied = false;

      // Triple threat: Outdated + Datacenter + Behavior = Absolutely bot (+40)
      if (!$comboApplied && $hasOutdated && $hasDatacenter && $hasBehavior) {
        $data['score'] += 40;
        $data['reasons'][] = 'combo:triple_threat';
        $comboApplied = true;
      }

      // Known bot + Datacenter = Definitely bot (+25)
      if (!$comboApplied && $hasKnownBot && $hasDatacenter) {
        $data['score'] += 25;
        $data['reasons'][] = 'combo:known+datacenter';
        $comboApplied = true;
      }

      // Spam referrer + Datacenter IP = Almost certainly bot (+25)
      if (!$comboApplied && $hasSpamReferrer && $hasDatacenter) {
        $data['score'] += 25;
        $data['reasons'][] = 'combo:spam_referrer+datacenter';
        $comboApplied = true;
      }

      // Spam referrer + Outdated browser = Very suspicious (+20)
      if (!$comboApplied && $hasSpamReferrer && $hasOutdated) {
        $data['score'] += 20;
        $data['reasons'][] = 'combo:spam_referrer+outdated';
        $comboApplied = true;
      }

      // Outdated browser + Datacenter IP = Almost certainly bot (+25)
      if (!$comboApplied && $hasOutdated && $hasDatacenter) {
        $data['score'] += 25;
        $data['reasons'][] = 'combo:outdated+datacenter';
        $comboApplied = true;
      }

      // Outdated browser + Behavioral signal = Very suspicious (+20)
      if (!$comboApplied && $hasOutdated && $hasBehavior) {
        $data['score'] += 20;
        $data['reasons'][] = 'combo:outdated+behavior';
        $comboApplied = true;
      }

      // Datacenter IP + Behavioral signal = Likely bot (+15)
      if (!$comboApplied && $hasDatacenter && $hasBehavior) {
        $data['score'] += 15;
        $data['reasons'][] = 'combo:datacenter+behavior';
        $comboApplied = true;
      }

      // Custom bot pattern + Outdated = Definitely bot (+15)
      if (!$comboApplied && $hasCustomBot && $hasOutdated) {
        $data['score'] += 15;
        $data['reasons'][] = 'combo:custom+outdated';
        $comboApplied = true;
      }

      // Outdated browser + Single-page session = Suspicious (+15)
      // Common bot pattern: hit one page with outdated UA and leave
      if (!$comboApplied && $hasOutdated && $hasSinglePage) {
        $data['score'] += 15;
        $data['reasons'][] = 'combo:outdated+singlepage';
        $comboApplied = true;
      }

      if ($data['score'] > $originalScore) {
        $boosted++;
      }
    }
    unset($data); // Break reference

    $this->stdout(sprintf("Combination bonuses applied to %d sessions\n", $boosted), Console::FG_YELLOW);
  }

  /**
   * Commit all collected scores to the database
   *
   * is_bot follows the score: >= 70 bot (1), 50-69 suspected (2), below 50
   * unchanged (a visitor stays 0, a suspected session stays 2: suspected is
   * sticky). Page views follow their session, but a page view flagged as a
   * bot at recording (1) is never lowered. Unscored sessions are not touched.
   */
  protected function commitScores(): void
  {
    if ($this->dryRun) {
      $this->stdout("DRY RUN: Would commit scores for " . count($this->sessionScores) . " sessions\n");
      return;
    }

    $db = Yii::$app->db;
    $committed = 0;
    $highCount = 0;
    $suspectedCount = 0;
    $mediumCount = 0;
    $lowCount = 0;

    $hasReasonColumn = $this->hasColumn('analytics_sessions', 'bot_reason');

    // Commit in chunks inside a transaction. Previously every session cost two
    // separate round-trips (one UPDATE per session, plus one per bot session
    // against analytics_page_views), which made this step take tens of minutes.
    foreach (array_chunk($this->sessionScores, $this->batchSize, true) as $chunk) {
      $idsByState = [self::IS_BOT_YES => [], self::IS_BOT_SUSPECTED => [], self::IS_BOT_NO => []];
      $chunkMedium = 0;
      $transaction = $db->beginTransaction();

      try {
        foreach ($chunk as $sessionId => $data) {
          $score = min(100, $data['score']); // Cap at 100
          $reasons = implode(',', array_unique($data['reasons']));
          $state = $this->botStateForScore($score);
          $idsByState[$state][] = $sessionId;

          // MEDIUM overlaps SUSPECTED (30-69); counted for the review hint
          if ($this->getConfidenceLevel($score) === 'medium') {
            $chunkMedium++;
          }

          $updateData = ['bot_score' => $score];
          // Below 50 is_bot is left alone: suspected (2) is sticky
          if ($state !== self::IS_BOT_NO) {
            $updateData['is_bot'] = $state;
          }

          if ($hasReasonColumn) {
            $updateData['bot_reason'] = substr($reasons, 0, 255);
          }

          // A session flagged as a bot during the run (recording) is never lowered
          $db->createCommand()
            ->update('analytics_sessions', $updateData, [
              'and', ['session_id' => $sessionId], ['<>', 'is_bot', self::IS_BOT_YES],
            ])
            ->execute();
        }

        // Page views follow their sessions, one statement per state and chunk
        if (!empty($idsByState[self::IS_BOT_YES])) {
          $db->createCommand()
            ->update('analytics_page_views', ['is_bot' => self::IS_BOT_YES], ['session_id' => $idsByState[self::IS_BOT_YES]])
            ->execute();
        }
        // Every session of the chunk that is now suspected (newly, or already
        // and kept by the sticky rule): its counted page views, including ones
        // recorded since it became suspected, become suspected too
        $suspectedIds = (new \yii\db\Query())
          ->select('session_id')
          ->from('analytics_sessions')
          ->where(['session_id' => array_map('strval', array_keys($chunk)), 'is_bot' => self::IS_BOT_SUSPECTED])
          ->column($db);
        if (!empty($suspectedIds)) {
          $db->createCommand()
            ->update('analytics_page_views', ['is_bot' => self::IS_BOT_SUSPECTED], [
              'session_id' => $suspectedIds,
              'is_bot' => self::IS_BOT_NO,
            ])
            ->execute();
        }

        $transaction->commit();

        $committed += count($chunk);
        $highCount += count($idsByState[self::IS_BOT_YES]);
        $suspectedCount += count($idsByState[self::IS_BOT_SUSPECTED]);
        $mediumCount += $chunkMedium;
        $lowCount += count($idsByState[self::IS_BOT_NO]);
      } catch (\Exception $e) {
        $transaction->rollBack();
        $this->stderr("Error committing score chunk: " . $e->getMessage() . "\n", Console::FG_RED);
      }
    }

    $this->stdout(sprintf(
      "Committed scores: %d total (bot >= %d: %d, suspected >= %d: %d, below: %d; medium for review: %d)\n",
      $committed, self::SCORE_HIGH_CONFIDENCE, $highCount, self::SCORE_SUSPECTED, $suspectedCount, $lowCount, $mediumCount
    ), Console::FG_YELLOW);
  }

  /**
   * Delete only high-confidence bot traffic
   */
  protected function deleteHighConfidenceBots(): void
  {
    if ($this->dryRun) {
      $this->stdout("DRY RUN: Would delete high-confidence bots\n");
      return;
    }

    $db = Yii::$app->db;

    try {
      // Count before deletion
      $botSessionsCount = $db->createCommand("
        SELECT COUNT(*) FROM analytics_sessions WHERE is_bot = 1
      ")->queryScalar();

      $botPageViewsCount = $db->createCommand("
        SELECT COUNT(*) FROM analytics_page_views WHERE is_bot = 1
      ")->queryScalar();

      // A session flagged as a bot at recording keeps the page views recorded
      // before that at 0; mark them so they are deleted with it instead of
      // staying behind, counted and orphaned. Same window as the scoring.
      $db->createCommand("
        UPDATE analytics_page_views pv
        INNER JOIN analytics_sessions s ON pv.session_id = s.session_id
        SET pv.is_bot = :bot
        WHERE s.is_bot = :bot2 AND pv.is_bot <> :bot3" . $this->sessionWindowSql('s') . "
      ")
        ->bindValue(':bot', self::IS_BOT_YES)
        ->bindValue(':bot2', self::IS_BOT_YES)
        ->bindValue(':bot3', self::IS_BOT_YES)
        ->execute();

      // All three deletes run in batches. A single unbounded DELETE over a backlog
      // of millions of rows builds one enormous transaction and its undo log, and
      // typically ends in a lock wait timeout on shared hosting.
      $deletedElementViews = $this->deleteBotElementViews();

      $deletedPageViews = $this->deleteInBatches("
        DELETE FROM analytics_page_views WHERE is_bot = 1 LIMIT :limit
      ", 'bot page views');

      // Sessions last: the two statements above join against / are identified by
      // is_bot on this table, so removing it first would orphan their rows.
      $deletedSessions = $this->deleteInBatches("
        DELETE FROM analytics_sessions WHERE is_bot = 1 LIMIT :limit
      ", 'bot sessions');

      $this->stdout(sprintf(
        "\nHigh-confidence bots deleted: %d sessions, %d page views\n",
        $deletedSessions, $deletedPageViews
      ), Console::FG_YELLOW);

    } catch (\Exception $e) {
      $this->stderr("Error deleting bot traffic: " . $e->getMessage() . "\n", Console::FG_RED);
    }
  }

  /**
   * Delete element views belonging to bot sessions, in batches.
   *
   * analytics_element_views has no index on session_id, and MariaDB rejects LIMIT
   * on a multi-table DELETE, so rows are located by walking the primary key
   * forward and deleted by id list. Over a full run this costs a single pass of
   * the table rather than one scan per batch.
   *
   * @return int Total number of rows deleted
   */
  protected function deleteBotElementViews(): int
  {
    $db = Yii::$app->db;
    $total = 0;
    $lastId = 0;

    do {
      $ids = $db->createCommand("
        SELECT ev.id
        FROM analytics_element_views ev
        INNER JOIN analytics_sessions s ON ev.session_id = s.session_id
        WHERE s.is_bot = 1
          AND ev.id > :lastId
        ORDER BY ev.id
        LIMIT :limit
      ")
        ->bindValue(':lastId', $lastId)
        ->bindValue(':limit', $this->batchSize)
        ->queryColumn();

      if (empty($ids)) {
        break;
      }

      $lastId = end($ids);

      $total += $db->createCommand()
        ->delete('analytics_element_views', ['id' => $ids])
        ->execute();

      $this->stdout(sprintf("  deleted bot element views so far: %d\r", $total));
    } while (count($ids) == $this->batchSize);

    $this->stdout(sprintf("Deleted %d bot element views\n", $total));

    return $total;
  }

  /**
   * Run a DELETE ... LIMIT :limit statement repeatedly until it stops matching rows.
   *
   * @param string $sql   Statement containing a :limit placeholder
   * @param string $label Human readable row description for progress output
   * @return int Total number of rows deleted
   */
  protected function deleteInBatches(string $sql, string $label): int
  {
    $db = Yii::$app->db;
    $total = 0;

    do {
      $deleted = $db->createCommand($sql)
        ->bindValue(':limit', $this->batchSize)
        ->execute();

      $total += $deleted;

      if ($deleted > 0) {
        $this->stdout(sprintf("  deleted %s so far: %d\r", $label, $total));
      }
    } while ($deleted == $this->batchSize);

    $this->stdout(sprintf("Deleted %d %s\n", $total, $label));

    return $total;
  }

  /**
   * Process page views table (existing method stays the same)
   */
  protected function processPageViews()
  {
    $db = Yii::$app->db;

    $totalProcessed = 0;
    $totalBotsFound = 0;
    $offset = 0;

    do {
      $records = $db->createCommand("
                SELECT id, user_agent
                FROM analytics_page_views
                WHERE is_bot = 0
                LIMIT :limit OFFSET :offset
            ")
        ->bindValue(':limit', $this->batchSize)
        ->bindValue(':offset', $offset)
        ->queryAll();

      if (empty($records)) {
        break;
      }

      $botsInBatch = 0;
      $transaction = $db->beginTransaction();

      try {
        foreach ($records as $record) {
          if ($this->isBot($record['user_agent'])) {
            if (!$this->dryRun) {
              $db->createCommand()
                ->update('analytics_page_views', ['is_bot' => 1], ['id' => $record['id']])
                ->execute();
            }
            $botsInBatch++;
            $totalBotsFound++;
          }
        }

        $transaction->commit();
      } catch (\Exception $e) {
        $transaction->rollBack();
        $this->stderr("Error processing page views batch: " . $e->getMessage() . "\n", Console::FG_RED);
        return false;
      }

      $totalProcessed += count($records);
      $offset += $this->batchSize;

      $this->stdout(sprintf(
        "Processed %d page view records (found %d bots)\n",
        $totalProcessed,
        $botsInBatch
      ));

    } while (count($records) == $this->batchSize);

    $this->stdout(sprintf(
      "Page views: %d records processed, %d bots found (%.2f%%)\n",
      $totalProcessed,
      $totalBotsFound,
      $totalProcessed > 0 ? ($totalBotsFound / $totalProcessed * 100) : 0
    ), Console::FG_YELLOW);

    return ['processed' => $totalProcessed, 'bots' => $totalBotsFound];
  }

  /**
   * Process sessions table (existing method stays the same)
   */
  protected function processSessions()
  {
    $db = Yii::$app->db;

    $totalProcessed = 0;
    $totalBotsFound = 0;
    $offset = 0;

    do {
      $records = $db->createCommand("
                SELECT session_id, user_agent
                FROM analytics_sessions
                WHERE is_bot = 0
                LIMIT :limit OFFSET :offset
            ")
        ->bindValue(':limit', $this->batchSize)
        ->bindValue(':offset', $offset)
        ->queryAll();

      if (empty($records)) {
        break;
      }

      $botsInBatch = 0;
      $transaction = $db->beginTransaction();

      try {
        foreach ($records as $record) {
          if ($this->isBot($record['user_agent'])) {
            if (!$this->dryRun) {
              $db->createCommand()
                ->update('analytics_sessions', ['is_bot' => 1], ['session_id' => $record['session_id']])
                ->execute();
            }
            $botsInBatch++;
            $totalBotsFound++;
          }
        }

        $transaction->commit();
      } catch (\Exception $e) {
        $transaction->rollBack();
        $this->stderr("Error processing sessions batch: " . $e->getMessage() . "\n", Console::FG_RED);
        return false;
      }

      $totalProcessed += count($records);
      $offset += $this->batchSize;

      $this->stdout(sprintf(
        "Processed %d session records (found %d bots)\n",
        $totalProcessed,
        $botsInBatch
      ));

    } while (count($records) == $this->batchSize);

    $this->stdout(sprintf(
      "Sessions: %d records processed, %d bots found (%.2f%%)\n",
      $totalProcessed,
      $totalBotsFound,
      $totalProcessed > 0 ? ($totalBotsFound / $totalProcessed * 100) : 0
    ), Console::FG_YELLOW);

    return ['processed' => $totalProcessed, 'bots' => $totalBotsFound];
  }

  /**
   * Detect volume-based anomalies
   */
  protected function detectVolumeAnomalies()
  {
    $db = Yii::$app->db;
    $detectedBots = 0;

    // Check hourly volumes
    $this->stdout("Checking hourly request volumes...\n");
    $hourlyAnomalies = $db->createCommand("
            SELECT 
                s.session_id,
                COUNT(*) as request_count,
                MIN(pv.created_at) as first_request,
                MAX(pv.created_at) as last_request
            FROM analytics_sessions s
            JOIN analytics_page_views pv ON s.session_id = pv.session_id
            WHERE s.is_bot = 0 
                AND pv.is_bot = 0
                AND pv.created_at >= DATE_SUB(NOW(), INTERVAL 1 HOUR)
            GROUP BY s.session_id
            HAVING request_count > :threshold
        ")
      ->bindValue(':threshold', $this->thresholds['session_requests_per_hour'])
      ->queryAll();

    foreach ($hourlyAnomalies as $anomaly) {
      $this->markAsBot($anomaly['session_id'], 'high_volume_hourly');
      $detectedBots++;
    }

    // Check daily volumes
    $this->stdout("Checking daily request volumes...\n");
    $dailyAnomalies = $db->createCommand("
            SELECT 
                s.session_id,
                COUNT(*) as request_count
            FROM analytics_sessions s
            JOIN analytics_page_views pv ON s.session_id = pv.session_id
            WHERE s.is_bot = 0 
                AND pv.is_bot = 0
                AND pv.created_at >= DATE_SUB(NOW(), INTERVAL 1 DAY)
            GROUP BY s.session_id
            HAVING request_count > :threshold
        ")
      ->bindValue(':threshold', $this->thresholds['session_requests_per_day'])
      ->queryAll();

    foreach ($dailyAnomalies as $anomaly) {
      $this->markAsBot($anomaly['session_id'], 'high_volume_daily');
      $detectedBots++;
    }

    // Check URL diversity (systematic crawlers)
    $this->stdout("Checking URL diversity patterns...\n");
    $crawlers = $db->createCommand("
            SELECT 
                s.session_id,
                COUNT(*) as total_requests,
                COUNT(DISTINCT pv.url) as unique_urls,
                COUNT(DISTINCT pv.url) / COUNT(*) as url_diversity
            FROM analytics_sessions s
            JOIN analytics_page_views pv ON s.session_id = pv.session_id
            WHERE s.is_bot = 0 
                AND pv.is_bot = 0
                AND pv.created_at >= DATE_SUB(NOW(), INTERVAL 1 DAY)
            GROUP BY s.session_id
            HAVING total_requests > :min_requests
                AND url_diversity > :diversity_threshold
        ")
      ->bindValue(':min_requests', $this->thresholds['min_requests_for_pattern_detection'])
      ->bindValue(':diversity_threshold', $this->thresholds['url_diversity_threshold'])
      ->queryAll();

    foreach ($crawlers as $crawler) {
      $this->markAsBot($crawler['session_id'], 'systematic_crawler');
      $detectedBots++;
    }

    // Check IP-based volume (same IP, many sessions)
    $this->stdout("Checking IP-based request volumes...\n");
    $ipAnomalies = $db->createCommand("
            SELECT
                s.ip_address,
                COUNT(DISTINCT s.session_id) as session_count,
                COUNT(*) as total_requests
            FROM analytics_sessions s
            JOIN analytics_page_views pv ON s.session_id = pv.session_id
            WHERE s.is_bot = 0
                AND pv.is_bot = 0
                AND s.ip_address IS NOT NULL
                AND s.ip_address != ''
                AND pv.created_at >= DATE_SUB(NOW(), INTERVAL 1 DAY)
            GROUP BY s.ip_address
            HAVING session_count > :max_sessions OR total_requests > :threshold
        ")
      ->bindValue(':max_sessions', $this->thresholds['max_sessions_per_ip'] ?? 10)
      ->bindValue(':threshold', $this->thresholds['ip_requests_per_day'])
      ->queryAll();

    foreach ($ipAnomalies as $anomaly) {
      // Mark all sessions from this IP as bots
      $sessions = $db->createCommand("
                SELECT session_id FROM analytics_sessions
                WHERE ip_address = :ip AND is_bot = 0
            ")
        ->bindValue(':ip', $anomaly['ip_address'])
        ->queryColumn();

      foreach ($sessions as $sessionId) {
        $this->markAsBot($sessionId, 'high_volume_ip');
        $detectedBots++;
      }

      $this->stdout(sprintf(
        "  IP %s: %d sessions, %d requests\n",
        $anomaly['ip_address'],
        $anomaly['session_count'],
        $anomaly['total_requests']
      ));
    }

    $this->stdout(sprintf(
      "Volume anomaly detection: found %d bots\n",
      $detectedBots
    ), Console::FG_YELLOW);
  }

  /**
   * Detect timing-based patterns
   */
  protected function detectTimingPatterns()
  {
    $db = Yii::$app->db;
    $detectedBots = 0;

    $this->stdout("Analyzing request timing patterns...\n");

    // Get sessions with consistent timing intervals
    $timingAnomalies = $db->createCommand("
            SELECT
                session_id,
                AVG(time_diff) as avg_interval,
                STDDEV(time_diff) as stddev_interval,
                COUNT(*) as interval_count
            FROM (
                SELECT
                    pv.session_id,
                    TIMESTAMPDIFF(SECOND,
                        LAG(pv.created_at) OVER (PARTITION BY pv.session_id ORDER BY pv.created_at),
                        pv.created_at
                    ) as time_diff
                FROM analytics_page_views pv
                INNER JOIN analytics_sessions s ON pv.session_id = s.session_id
                WHERE pv.created_at >= DATE_SUB(NOW(), INTERVAL 1 DAY)
                    AND pv.is_bot = 0
                    AND s.is_bot = 0
            ) as intervals
            WHERE time_diff IS NOT NULL
                AND time_diff < 300  -- Ignore gaps > 5 minutes
            GROUP BY session_id
            HAVING interval_count > 20  -- Need enough data points
                AND avg_interval < :max_interval
                AND stddev_interval < :consistency_threshold
        ")
      ->bindValue(':max_interval', 10)  // Max 10 seconds average
      ->bindValue(':consistency_threshold', $this->thresholds['consistent_interval_threshold'])
      ->queryAll();

    foreach ($timingAnomalies as $anomaly) {
      $this->stdout(sprintf(
        "  Bot pattern: session %s, avg interval %.2fs (stddev: %.2f)\n",
        substr($anomaly['session_id'], 0, 8),
        $anomaly['avg_interval'],
        $anomaly['stddev_interval']
      ));
      $this->markAsBot($anomaly['session_id'], 'robotic_timing');
      $detectedBots++;
    }

    $this->stdout(sprintf(
      "Timing pattern detection: found %d bots\n",
      $detectedBots
    ), Console::FG_YELLOW);
  }

  /**
   * Detect crawling patterns
   */
  protected function detectCrawlingPatterns()
  {
    $db = Yii::$app->db;
    $detectedBots = 0;

    // Detect sequential pagination crawling
    $this->stdout("Checking for sequential pagination patterns...\n");

    $paginationCrawlers = $db->createCommand("
            SELECT
                pv.session_id,
                GROUP_CONCAT(DISTINCT pv.url ORDER BY pv.created_at) as url_sequence
            FROM analytics_page_views pv
            INNER JOIN analytics_sessions s ON pv.session_id = s.session_id
            WHERE pv.is_bot = 0
                AND s.is_bot = 0
                AND pv.created_at >= DATE_SUB(NOW(), INTERVAL 1 DAY)
                AND (pv.url LIKE '%page=%' OR pv.url LIKE '%/page/%' OR pv.url LIKE '%&p=%')
            GROUP BY pv.session_id
            HAVING COUNT(*) > :threshold
        ")
      ->bindValue(':threshold', $this->thresholds['sequential_page_threshold'])
      ->queryAll();

    foreach ($paginationCrawlers as $crawler) {
      if ($this->hasSequentialPattern($crawler['url_sequence'])) {
        $this->markAsBot($crawler['session_id'], 'sequential_crawler');
        $detectedBots++;
      }
    }

    $this->stdout(sprintf(
      "Crawling pattern detection: found %d bots\n",
      $detectedBots
    ), Console::FG_YELLOW);
  }

  /**
   * Get the datacenter IP service instance
   *
   * @return DatacenterIpService
   */
  protected function getDatacenterIpService(): DatacenterIpService
  {
    if ($this->_datacenterIpService === null) {
      $this->_datacenterIpService = new DatacenterIpService();

      // Wire up ASN database path from thresholds config
      $asnPath = $this->thresholds['asn_database_path'] ?? null;
      if ($asnPath !== null && file_exists($asnPath)) {
        $this->_datacenterIpService->asnDatabasePath = $asnPath;
      }
    }
    return $this->_datacenterIpService;
  }

  /**
   * Get the referrer spam service instance
   *
   * @return ReferrerSpamService
   */
  protected function getReferrerSpamService(): ReferrerSpamService
  {
    if ($this->_referrerSpamService === null) {
      $this->_referrerSpamService = new ReferrerSpamService();
    }
    return $this->_referrerSpamService;
  }

  /**
   * Detect sessions from datacenter IPs
   */
  protected function detectDatacenterIps(): void
  {
    $db = Yii::$app->db;
    $detectedBots = 0;
    $providerCounts = [];

    $service = $this->getDatacenterIpService();

    // Refresh IP list cache
    $this->stdout("Loading datacenter IP ranges...\n");
    $rangeCount = $service->refreshCache();
    $this->stdout(sprintf("Loaded %d IP ranges\n", $rangeCount));

    // Get unique IPs from non-bot sessions
    $this->stdout("Checking session IPs against datacenter ranges...\n");

    $offset = 0;
    $totalChecked = 0;

    do {
      $sessions = $db->createCommand("
        SELECT DISTINCT s.session_id, s.ip_address
        FROM analytics_sessions s
        WHERE s.is_bot = 0
          AND s.ip_address IS NOT NULL
          AND s.ip_address != ''
        LIMIT :limit OFFSET :offset
      ")
        ->bindValue(':limit', $this->batchSize)
        ->bindValue(':offset', $offset)
        ->queryAll();

      if (empty($sessions)) {
        break;
      }

      $botsInBatch = 0;

      foreach ($sessions as $session) {
        $ip = $session['ip_address'];
        $datacenterInfo = $service->isDatacenterIp($ip);

        if ($datacenterInfo !== false && empty($datacenterInfo['suspected_only'])) {
          $provider = $datacenterInfo['provider'];

          // Track provider counts
          if (!isset($providerCounts[$provider])) {
            $providerCounts[$provider] = 0;
          }
          $providerCounts[$provider]++;

          $this->markAsBot($session['session_id'], 'datacenter_ip');
          $botsInBatch++;
          $detectedBots++;
        }
      }

      $totalChecked += count($sessions);
      $offset += $this->batchSize;

      if ($botsInBatch > 0) {
        $this->stdout(sprintf(
          "Checked %d sessions (found %d datacenter IPs)\n",
          $totalChecked,
          $botsInBatch
        ));
      }

    } while (count($sessions) == $this->batchSize);

    // Show provider breakdown
    if (!empty($providerCounts)) {
      arsort($providerCounts);
      $this->stdout("\nDatacenter providers detected:\n");
      foreach (array_slice($providerCounts, 0, 10) as $provider => $count) {
        $this->stdout(sprintf("  %s: %d sessions\n", $provider, $count));
      }
    }

    $this->stdout(sprintf(
      "\nDatacenter IP detection: found %d bots from %d providers\n",
      $detectedBots,
      count($providerCounts)
    ), Console::FG_YELLOW);
  }

  /**
   * Enhanced bot detection with configurable rules
   */
  protected function isBot($userAgent, ?DeviceDetector $dd = null)
  {
    // Create DeviceDetector internally if not passed
    if ($dd === null) {
      $dd = new DeviceDetector($userAgent);
      $dd->parse();
    }

    // First check with the library
    if ($dd->isBot()) {
      return true;
    }

    // Check for dead browsers
    if ($this->hasDeadBrowser($userAgent, $dd)) {
      return true;
    }

    // Check for significantly outdated browsers
    if ($this->getBrowserAgeScore($userAgent, $dd) >= 40) {
      return true;
    }

    // Custom rules for edge cases
    if ($this->hasCustomBotPattern($userAgent)) {
      return true;
    }

    return false;
  }

  /**
   * Day the current browser versions are computed for
   */
  protected function today(): \DateTimeImmutable
  {
    return new \DateTimeImmutable($this->today ?? 'today');
  }

  /**
   * Calculate browser age score (0-50 points based on how outdated)
   * Returns higher scores for older browsers. Current versions are computed
   * from the date (BrowserVersions), never hardcoded.
   *
   * @param string $userAgent Raw user agent string
   * @param DeviceDetector|null $dd Optional parsed DeviceDetector instance
   * @return int Score 0-50
   */
  protected function getBrowserAgeScore($userAgent, ?DeviceDetector $dd = null): int
  {
    $userAgent = (string)$userAgent;
    $today = $this->today();
    // The reduced Chromium UA always says "Android 10; K": its OS version says nothing
    $frozenAndroid = BrowserVersions::isFrozenAndroid($userAgent);
    // Safari 26+ and Chrome on iOS say a frozen "OS 18_6" / "OS 18_7": score the browser instead
    $frozenIos = BrowserVersions::isFrozenIos($userAgent);

    // When DeviceDetector is available, use structured data
    if ($dd !== null) {
      $client = $dd->getClient();
      $os = $dd->getOs();

      // Score OS version
      $osName = $os['name'] ?? '';
      $osFrozen = ($frozenAndroid && strtolower($osName) === 'android')
        || ($frozenIos && strtolower($osName) === 'ios');
      if (!$osFrozen) {
        $osScore = $this->scoreOsVersion($osName, $os['version'] ?? '', $today);
        if ($osScore > 0) {
          return $osScore;
        }
      }

      // Score browser version
      $browserScore = $this->scoreBrowserVersion(
        $client['name'] ?? '',
        $client['version'] ?? '',
        $today
      );
      if ($browserScore > 0) {
        return $browserScore;
      }
    }

    // Regex fallback when DeviceDetector is not available (or found nothing),
    // scored with the same rules as the DeviceDetector path

    // iOS version check; for a frozen OS version the browser version instead
    if ($frozenIos) {
      if (preg_match('/CriOS\/(\d+)\./', $userAgent, $matches)) {
        return $this->scoreOutdatedRelease('chrome', intval($matches[1]), $today);
      }
      if (preg_match('/Version\/(\d+)\.\d+.*Safari/', $userAgent, $matches)) {
        return $this->scoreAppleAge(intval($matches[1]), $today);
      }
      return 0;
    }
    if (preg_match('/(?:iPhone OS|CPU OS) (\d+)[_\.]/', $userAgent, $matches)) {
      return $this->scoreAppleAge(intval($matches[1]), $today);
    }

    // Android version check (never for the frozen UA)
    if (preg_match('/Android (\d+)/', $userAgent, $matches)) {
      return $frozenAndroid ? 0 : $this->scoreAndroidAge(intval($matches[1]), $today);
    }

    // Chrome version check (releases every 4 weeks, ~13/year)
    if (preg_match('/Chrome\/(\d+)\./', $userAgent, $matches)) {
      return $this->scoreOutdatedRelease('chrome', intval($matches[1]), $today);
    }

    // Firefox version check (similar release cycle to Chrome)
    if (preg_match('/Firefox\/(\d+)\./', $userAgent, $matches)) {
      return $this->scoreOutdatedRelease('firefox', intval($matches[1]), $today);
    }

    // Safari desktop version check (Version/X.Y...Safari)
    if (preg_match('/Version\/(\d+)\.\d+.*Safari/', $userAgent, $matches)) {
      return $this->scoreAppleAge(intval($matches[1]), $today);
    }

    return 0;
  }

  /**
   * Score a Chrome/Firefox major version by how long it has been outdated:
   * days since its successor was released (BrowserVersions::outdatedDays).
   * Measuring age in days keeps the tiers meaningful across the switch from a
   * 4-week to a 2-week release cadence; the thresholds equal the former
   * 52/26/13/6 versions behind at the 4-week cadence.
   */
  protected function scoreOutdatedRelease(string $browser, int $major, \DateTimeImmutable $today): int
  {
    // Garbage versions from crafted user agents (Chrome/99999999999) are not
    // scored: nothing above the current release plus a margin is a real version
    if ($major <= 0 || $major > BrowserVersions::current($browser, $today) + 10) {
      return 0;
    }

    $days = BrowserVersions::outdatedDays($browser, $major, $today);
    if ($days >= 1456) return 50;
    if ($days >= 728) return 40;
    if ($days >= 364) return 30;
    if ($days >= 168) return 20;
    return 0;
  }

  /**
   * Score an iOS / Safari major version by release years behind the newest.
   * One year behind is normal for weeks after each September release.
   */
  protected function scoreAppleAge(int $major, \DateTimeImmutable $today): int
  {
    if ($major <= 0) {
      return 0;
    }

    $years = BrowserVersions::currentAppleYear($today) - BrowserVersions::appleYear($major);
    if ($years >= 5) return 50;
    if ($years >= 3) return 40;
    if ($years >= 2) return 30;
    return 0;
  }

  /**
   * Score an Android major version by release years behind the newest
   */
  protected function scoreAndroidAge(int $major, \DateTimeImmutable $today): int
  {
    if ($major <= 0) {
      return 0;
    }

    $years = BrowserVersions::currentAndroidYear($today) - BrowserVersions::androidYear($major);
    if ($years >= 6) return 50;
    if ($years >= 4) return 30;
    return 0;
  }

  /**
   * Score browser version using DeviceDetector structured data
   */
  protected function scoreBrowserVersion(string $name, string $version, \DateTimeImmutable $today): int
  {
    if (empty($name) || empty($version)) {
      return 0;
    }

    $majorVersion = intval($version);
    if ($majorVersion <= 0) {
      return 0;
    }

    $name = strtolower($name);

    // Chrome / Chrome Mobile / Chromium
    if (str_contains($name, 'chrome') || str_contains($name, 'chromium')) {
      return $this->scoreOutdatedRelease('chrome', $majorVersion, $today);
    }

    // Firefox / Firefox Mobile
    if (str_contains($name, 'firefox')) {
      return $this->scoreOutdatedRelease('firefox', $majorVersion, $today);
    }

    // Safari / Mobile Safari
    if (str_contains($name, 'safari')) {
      return $this->scoreAppleAge($majorVersion, $today);
    }

    return 0;
  }

  /**
   * Score OS version using DeviceDetector structured data
   */
  protected function scoreOsVersion(string $name, string $version, \DateTimeImmutable $today): int
  {
    if (empty($name) || empty($version)) {
      return 0;
    }

    $majorVersion = intval($version);
    if ($majorVersion <= 0) {
      return 0;
    }

    $name = strtolower($name);

    if ($name === 'ios') {
      return $this->scoreAppleAge($majorVersion, $today);
    }

    if ($name === 'android') {
      return $this->scoreAndroidAge($majorVersion, $today);
    }

    return 0;
  }

  /**
   * iOS in-app browser (WKWebView): iPhone/iPad, AppleWebKit and "Mobile/",
   * but no "Safari" token
   */
  protected function isIosWebView(string $userAgent): bool
  {
    return (bool)preg_match('/\((?:iPhone|iPad)[;)]/', $userAgent)
      && str_contains($userAgent, 'AppleWebKit')
      && (bool)preg_match('/\bMobile\//', $userAgent);
  }

  /**
   * Check for completely dead browsers (always suspicious)
   * These get a hard 50 points regardless of version
   *
   * @param string $userAgent Raw user agent string
   * @param DeviceDetector|null $dd Optional parsed DeviceDetector instance
   * @return bool
   */
  protected function hasDeadBrowser($userAgent, ?DeviceDetector $dd = null): bool
  {
    // DeviceDetector structured checks
    if ($dd !== null) {
      $client = $dd->getClient();
      $os = $dd->getOs();
      $browserName = strtolower($client['name'] ?? '');
      $osName = strtolower($os['name'] ?? '');
      $osVersion = $os['version'] ?? '';

      // Dead browsers
      $deadBrowsers = ['opera mini', 'konqueror', 'palemoon', 'pale moon', 'internet explorer'];
      foreach ($deadBrowsers as $dead) {
        if ($browserName === $dead) {
          return true;
        }
      }

      // Dead OS: Windows < 6.1 (XP = 5.1, Vista = 6.0)
      if ($osName === 'windows' && !empty($osVersion)) {
        $parts = explode('.', $osVersion);
        $major = intval($parts[0] ?? 0);
        $minor = intval($parts[1] ?? 0);
        if ($major < 6 || ($major === 6 && $minor < 1)) {
          return true;
        }
      }

      // Dead OS: macOS < 10.14
      if (str_contains($osName, 'mac') && !empty($osVersion)) {
        $parts = explode('.', $osVersion);
        $major = intval($parts[0] ?? 0);
        $minor = intval($parts[1] ?? 0);
        if ($major === 10 && $minor < 14) {
          return true;
        }
      }
    }

    // Regex fallback checks (kept for backward compat)
    // Opera Mini (all versions - mostly bots now)
    if (str_contains($userAgent, 'Opera Mini')) {
      return true;
    }

    // Old Opera versions (8.x, 9.x)
    if (preg_match('/Opera\/[89]\./', $userAgent)) {
      return true;
    }

    // Windows XP/Vista (NT 5.x, NT 6.0) - dead OSes
    if (preg_match('/Windows NT [56]\.[01]/', $userAgent)) {
      return true;
    }

    // Konqueror (dead browser)
    if (str_contains($userAgent, 'Konqueror')) {
      return true;
    }

    // PaleMoon browser (often used by bots)
    if (str_contains($userAgent, 'PaleMoon')) {
      return true;
    }

    // Old Trident/IE 11
    if (preg_match('/Trident\/7\.0/', $userAgent)) {
      return true;
    }

    // Any old IE
    if (preg_match('/MSIE (?:[67]\.|8\.0|9\.0)/', $userAgent)) {
      return true;
    }

    // CFNetwork with Darwin (automated apps/scrapers)
    if (preg_match('/CFNetwork\/\d+ Darwin/', $userAgent)) {
      return true;
    }

    // KHTML without Chrome/Safari (Konqueror derivatives). Not for iOS in-app
    // browsers (WKWebView: LinkedIn, Instagram, Facebook, XING...), which send
    // no Safari token, nor for anything DeviceDetector identifies as a mobile app.
    if (str_contains($userAgent, 'KHTML') &&
      !str_contains($userAgent, 'Chrome') &&
      !str_contains($userAgent, 'Safari') &&
      !$this->isIosWebView($userAgent) &&
      !($dd !== null && $dd->getClient('type') === 'mobile app')) {
      return true;
    }

    // Slack/chatlyio crawlers
    if (str_contains($userAgent, 'chatlyio') || str_contains($userAgent, 'Slackbot')) {
      return true;
    }

    // Old macOS versions (10.13 and below = 2017 and older)
    if (preg_match('/Mac OS X 10[._](\d+)/', $userAgent, $matches)) {
      if (intval($matches[1]) < 14) {
        return true;
      }
    }

    return false;
  }

  /**
   * Check for outdated browser versions (legacy method - now uses age scoring)
   * @deprecated Use getBrowserAgeScore() instead
   */
  protected function hasOutdatedBrowser($userAgent, ?DeviceDetector $dd = null): bool
  {
    return $this->hasDeadBrowser($userAgent, $dd) || $this->getBrowserAgeScore($userAgent, $dd) >= 40;
  }

  /**
   * Check if URL sequence shows sequential pattern
   */
  protected function hasSequentialPattern($urlSequence)
  {
    $urls = explode(',', $urlSequence);
    if (count($urls) < 3) return false;

    // Extract page numbers from URLs
    $pageNumbers = [];
    foreach ($urls as $url) {
      if (preg_match('/(?:page=|\/page\/|&p=)(\d+)/', $url, $matches)) {
        $pageNumbers[] = intval($matches[1]);
      }
    }

    if (count($pageNumbers) < 3) return false;

    // Check if numbers are mostly sequential
    $sequential = 0;
    for ($i = 1; $i < count($pageNumbers); $i++) {
      $diff = $pageNumbers[$i] - $pageNumbers[$i - 1];
      if ($diff >= 0 && $diff <= 2) {
        $sequential++;
      }
    }

    return ($sequential / (count($pageNumbers) - 1)) > 0.7;
  }

  /**
   * Mark session and page views as bot
   */
  protected function markAsBot($sessionId, $reason = null)
  {
    if ($this->dryRun) {
      $this->stdout("Would mark session {$sessionId} as bot" . ($reason ? " (reason: {$reason})" : "") . "\n");
      return;
    }

    $db = Yii::$app->db;
    $transaction = $db->beginTransaction();

    try {
      // Update session
      $updateData = ['is_bot' => 1];
      if ($reason && $this->hasColumn('analytics_sessions', 'bot_reason')) {
        $updateData['bot_reason'] = $reason;
      }

      $db->createCommand()
        ->update('analytics_sessions', $updateData, ['session_id' => $sessionId])
        ->execute();

      // Update all page views
      $db->createCommand()
        ->update('analytics_page_views', ['is_bot' => 1], ['session_id' => $sessionId])
        ->execute();

      $transaction->commit();
    } catch (\Exception $e) {
      $transaction->rollBack();
      $this->stderr("Error marking session as bot: " . $e->getMessage() . "\n", Console::FG_RED);
    }
  }

  /**
   * Check if table has a column
   */
  protected function hasColumn($table, $column)
  {
    try {
      $schema = Yii::$app->db->getTableSchema($table);
      return $schema && isset($schema->columns[$column]);
    } catch (\Exception $e) {
      return false;
    }
  }

  /**
   * Update sessions based on page view bot status
   */
  protected function updateSessionsFromPageViews()
  {
    if ($this->dryRun) {
      $this->stdout("Skipping session updates in dry run mode\n");
      return;
    }

    $db = Yii::$app->db;
    $totalUpdated = 0;

    try {
      $updated = $db->createCommand("
                UPDATE analytics_sessions s
                INNER JOIN (
                    SELECT DISTINCT session_id
                    FROM analytics_page_views
                    WHERE is_bot = 1
                ) bot_pvs ON s.session_id = bot_pvs.session_id
                SET s.is_bot = 1
                WHERE s.is_bot = 0
            ")->execute();

      $totalUpdated = $updated;
    } catch (\Exception $e) {
      $this->stderr("Failed to update sessions: " . $e->getMessage() . "\n", Console::FG_RED);
    }

    $this->stdout(sprintf(
      "Updated %d sessions based on page view bot status\n",
      $totalUpdated
    ), Console::FG_YELLOW);
  }

  /**
   * Delete all bot traffic from database
   */
  protected function deleteBotTraffic()
  {
    if ($this->dryRun) {
      $this->stdout("Skipping bot deletion in dry run mode\n");
      return;
    }

    $db = Yii::$app->db;

    try {
      // Get counts before deletion for reporting
      $botPageViewsCount = $db->createCommand("
                SELECT COUNT(*) FROM analytics_page_views WHERE is_bot = 1
            ")->queryScalar();

      $botSessionsCount = $db->createCommand("
                SELECT COUNT(*) FROM analytics_sessions WHERE is_bot = 1
            ")->queryScalar();

      // Count element views from bot sessions
      $botElementViewsCount = $db->createCommand("
                SELECT COUNT(*)
                FROM analytics_element_views ev
                INNER JOIN analytics_sessions s ON ev.session_id = s.session_id
                WHERE s.is_bot = 1
            ")->queryScalar();

      // Delete element views from bot sessions FIRST (before deleting sessions)
      $deletedElementViews = $db->createCommand("
                DELETE ev FROM analytics_element_views ev
                INNER JOIN analytics_sessions s ON ev.session_id = s.session_id
                WHERE s.is_bot = 1
            ")->execute();

      $this->stdout(sprintf("Deleted %d bot element views\n", $deletedElementViews), Console::FG_YELLOW);

      // Delete bot page views
      $deletedPageViews = $db->createCommand("
                DELETE FROM analytics_page_views WHERE is_bot = 1
            ")->execute();

      $this->stdout(sprintf("Deleted %d bot page views\n", $deletedPageViews), Console::FG_YELLOW);

      // Delete bot sessions (do this LAST after element views are deleted)
      $deletedSessions = $db->createCommand("
                DELETE FROM analytics_sessions WHERE is_bot = 1
            ")->execute();

      $this->stdout(sprintf("Deleted %d bot sessions\n", $deletedSessions), Console::FG_YELLOW);

    } catch (\Exception $e) {
      $this->stderr("Error deleting bot traffic: " . $e->getMessage() . "\n", Console::FG_RED);
    }
  }

  /**
   * Show detection summary with confidence breakdown
   */
  protected function showDetectionSummary()
  {
    $db = Yii::$app->db;

    $this->stdout("\n" . str_repeat('=', 50) . "\n", Console::FG_GREEN);
    $this->stdout("Bot Detection Summary\n", Console::FG_GREEN);
    $this->stdout(str_repeat('=', 50) . "\n", Console::FG_GREEN);

    // Get stats with confidence breakdown
    $stats = $db->createCommand("
      SELECT
        (SELECT COUNT(*) FROM analytics_sessions) as total_sessions,
        (SELECT COUNT(*) FROM analytics_page_views) as total_page_views,
        (SELECT COUNT(*) FROM analytics_sessions WHERE bot_score >= :high) as high_confidence,
        (SELECT COUNT(*) FROM analytics_sessions WHERE bot_score >= :medium AND bot_score < :high2) as medium_confidence,
        (SELECT COUNT(*) FROM analytics_sessions WHERE bot_score > 0 AND bot_score < :medium2) as low_confidence,
        (SELECT COUNT(*) FROM analytics_sessions WHERE bot_score IS NULL OR bot_score = 0) as no_score,
        (SELECT COUNT(*) FROM analytics_sessions WHERE is_bot = :suspected) as suspected
    ")
      ->bindValue(':suspected', self::IS_BOT_SUSPECTED)
      ->bindValue(':high', self::SCORE_HIGH_CONFIDENCE)
      ->bindValue(':high2', self::SCORE_HIGH_CONFIDENCE)
      ->bindValue(':medium', self::SCORE_MEDIUM_CONFIDENCE)
      ->bindValue(':medium2', self::SCORE_MEDIUM_CONFIDENCE)
      ->queryOne();

    $this->stdout("\nRemaining traffic:\n");
    $this->stdout(sprintf("  Sessions:   %s\n", number_format($stats['total_sessions'])));
    $this->stdout(sprintf("  Page Views: %s\n", number_format($stats['total_page_views'])));

    $this->stdout("\nConfidence breakdown:\n");
    $this->stdout(sprintf("  HIGH (deleted):      %s\n", number_format($stats['high_confidence'])), Console::FG_RED);
    $this->stdout(sprintf("  MEDIUM (for review): %s\n", number_format($stats['medium_confidence'])), Console::FG_YELLOW);
    $this->stdout(sprintf("  of which SUSPECTED (is_bot = 2, excluded from statistics): %s\n", number_format($stats['suspected'])), Console::FG_YELLOW);
    $this->stdout(sprintf("  LOW (kept):          %s\n", number_format($stats['low_confidence'])), Console::FG_GREEN);
    $this->stdout(sprintf("  No score:            %s\n", number_format($stats['no_score'])));

    if ($stats['medium_confidence'] > 0) {
      $this->stdout("\nTip: Use 'bot-detection/review' to review medium-confidence sessions\n", Console::FG_CYAN);
    }

    if ($this->dryRun) {
      $this->stdout("\nDRY RUN completed - no changes were made\n", Console::FG_YELLOW);
    } else {
      $this->stdout("\nConfidence-based bot detection completed!\n", Console::FG_GREEN);
    }
  }

  /**
   * Review medium-confidence sessions
   */
  public function actionReview()
  {
    $db = Yii::$app->db;

    $this->stdout("Medium-Confidence Sessions for Review\n", Console::FG_YELLOW);
    $this->stdout(str_repeat('=', 70) . "\n");

    $sessions = $db->createCommand("
      SELECT s.session_id, s.ip_address, s.user_agent, s.bot_score,
        s.created_at, s.total_pages,
        (SELECT COUNT(*) FROM analytics_page_views pv WHERE pv.session_id = s.session_id) as page_views
      FROM analytics_sessions s
      WHERE s.bot_score >= :medium AND s.bot_score < :high
      ORDER BY s.bot_score DESC
      LIMIT 50
    ")
      ->bindValue(':medium', self::SCORE_MEDIUM_CONFIDENCE)
      ->bindValue(':high', self::SCORE_HIGH_CONFIDENCE)
      ->queryAll();

    if (empty($sessions)) {
      $this->stdout("\nNo medium-confidence sessions to review.\n", Console::FG_GREEN);
      return ExitCode::OK;
    }

    $this->stdout(sprintf("\nFound %d medium-confidence sessions (showing top 50):\n\n", count($sessions)));

    foreach ($sessions as $session) {
      // Get bot_reason if available
      $reason = '';
      if ($this->hasColumn('analytics_sessions', 'bot_reason')) {
        $reason = $db->createCommand("SELECT bot_reason FROM analytics_sessions WHERE session_id = :id")
          ->bindValue(':id', $session['session_id'])
          ->queryScalar();
      }

      $this->stdout(sprintf(
        "Session: %s\n",
        substr($session['session_id'], 0, 16)
      ), Console::FG_CYAN);
      $this->stdout(sprintf("  Score: %d | IP: %s | Pages: %d\n",
        $session['bot_score'],
        $session['ip_address'] ?? 'N/A',
        $session['page_views']
      ));
      $this->stdout(sprintf("  UA: %s\n", substr($session['user_agent'] ?? 'N/A', 0, 80)));
      if ($reason) {
        $this->stdout(sprintf("  Reasons: %s\n", $reason), Console::FG_YELLOW);
      }
      $this->stdout("\n");
    }

    $this->stdout("Actions available:\n", Console::FG_CYAN);
    $this->stdout("  bot-detection/promote <session_id>  - Mark as HIGH confidence (delete)\n");
    $this->stdout("  bot-detection/demote <session_id>   - Mark as legitimate (clear score)\n");

    return ExitCode::OK;
  }

  /**
   * Promote a session to high confidence (will be deleted)
   */
  public function actionPromote($sessionId)
  {
    $db = Yii::$app->db;

    $session = $db->createCommand("SELECT * FROM analytics_sessions WHERE session_id LIKE :id")
      ->bindValue(':id', $sessionId . '%')
      ->queryOne();

    if (!$session) {
      $this->stderr("Session not found: {$sessionId}\n", Console::FG_RED);
      return ExitCode::DATAERR;
    }

    $db->createCommand()
      ->update('analytics_sessions', [
        'is_bot' => 1,
        'bot_score' => self::SCORE_HIGH_CONFIDENCE,
      ], ['session_id' => $session['session_id']])
      ->execute();

    $db->createCommand()
      ->update('analytics_page_views', ['is_bot' => 1], ['session_id' => $session['session_id']])
      ->execute();

    $this->stdout("Session {$session['session_id']} promoted to HIGH confidence.\n", Console::FG_GREEN);
    $this->stdout("Run 'bot-detection' to delete it.\n");

    return ExitCode::OK;
  }

  /**
   * Demote a session to legitimate (clear bot score)
   */
  public function actionDemote($sessionId)
  {
    $db = Yii::$app->db;

    $session = $db->createCommand("SELECT * FROM analytics_sessions WHERE session_id LIKE :id")
      ->bindValue(':id', $sessionId . '%')
      ->queryOne();

    if (!$session) {
      $this->stderr("Session not found: {$sessionId}\n", Console::FG_RED);
      return ExitCode::DATAERR;
    }

    $db->createCommand()
      ->update('analytics_sessions', [
        'is_bot' => self::IS_BOT_NO,
        'bot_score' => 0,
      ], ['session_id' => $session['session_id']])
      ->execute();

    // Suspected page views are counted again; ones flagged at recording stay bots
    $db->createCommand()
      ->update('analytics_page_views', ['is_bot' => self::IS_BOT_NO], [
        'session_id' => $session['session_id'],
        'is_bot' => self::IS_BOT_SUSPECTED,
      ])
      ->execute();

    $this->stdout("Session {$session['session_id']} marked as legitimate.\n", Console::FG_GREEN);

    return ExitCode::OK;
  }

  /**
   * Show statistics about bot traffic with confidence breakdown
   */
  public function actionStats()
  {
    $this->stdout("Bot Traffic Statistics\n", Console::FG_GREEN);
    $this->stdout(str_repeat('=', 50) . "\n");

    $db = Yii::$app->db;

    // Page views stats
    $this->stdout("\nPage Views:\n", Console::FG_CYAN);
    $pvStats = $db->createCommand("
      SELECT
        COUNT(*) as total_records,
        SUM(CASE WHEN is_bot = 1 THEN 1 ELSE 0 END) as bot_records,
        SUM(CASE WHEN is_bot = 2 THEN 1 ELSE 0 END) as suspected_records,
        SUM(CASE WHEN is_bot = 0 THEN 1 ELSE 0 END) as human_records
      FROM analytics_page_views
    ")->queryOne();

    $this->stdout(sprintf(
      "  Total: %s | Bots: %s (%.2f%%) | Suspected: %s (%.2f%%) | Humans: %s (%.2f%%)\n",
      number_format($pvStats['total_records']),
      number_format($pvStats['bot_records']),
      $pvStats['total_records'] > 0 ? ($pvStats['bot_records'] / $pvStats['total_records'] * 100) : 0,
      number_format($pvStats['suspected_records'] ?? 0),
      $pvStats['total_records'] > 0 ? (($pvStats['suspected_records'] ?? 0) / $pvStats['total_records'] * 100) : 0,
      number_format($pvStats['human_records']),
      $pvStats['total_records'] > 0 ? ($pvStats['human_records'] / $pvStats['total_records'] * 100) : 0
    ));

    // Sessions stats
    $this->stdout("\nSessions:\n", Console::FG_CYAN);
    $sessionStats = $db->createCommand("
      SELECT
        COUNT(*) as total_records,
        SUM(CASE WHEN is_bot = 1 THEN 1 ELSE 0 END) as bot_records,
        SUM(CASE WHEN is_bot = 2 THEN 1 ELSE 0 END) as suspected_records,
        SUM(CASE WHEN is_bot = 0 THEN 1 ELSE 0 END) as human_records
      FROM analytics_sessions
    ")->queryOne();

    $this->stdout(sprintf(
      "  Total: %s | Bots: %s (%.2f%%) | Suspected: %s (%.2f%%) | Humans: %s (%.2f%%)\n",
      number_format($sessionStats['total_records']),
      number_format($sessionStats['bot_records']),
      $sessionStats['total_records'] > 0 ? ($sessionStats['bot_records'] / $sessionStats['total_records'] * 100) : 0,
      number_format($sessionStats['suspected_records'] ?? 0),
      $sessionStats['total_records'] > 0 ? (($sessionStats['suspected_records'] ?? 0) / $sessionStats['total_records'] * 100) : 0,
      number_format($sessionStats['human_records']),
      $sessionStats['total_records'] > 0 ? ($sessionStats['human_records'] / $sessionStats['total_records'] * 100) : 0
    ));

    // Confidence level breakdown
    $this->stdout("\nConfidence Level Breakdown:\n", Console::FG_YELLOW);
    $confidenceStats = $db->createCommand("
      SELECT
        SUM(CASE WHEN bot_score >= :high THEN 1 ELSE 0 END) as high_confidence,
        SUM(CASE WHEN bot_score >= :medium AND bot_score < :high2 THEN 1 ELSE 0 END) as medium_confidence,
        SUM(CASE WHEN bot_score > 0 AND bot_score < :medium2 THEN 1 ELSE 0 END) as low_confidence,
        SUM(CASE WHEN bot_score IS NULL OR bot_score = 0 THEN 1 ELSE 0 END) as no_score
      FROM analytics_sessions
    ")
      ->bindValue(':high', self::SCORE_HIGH_CONFIDENCE)
      ->bindValue(':high2', self::SCORE_HIGH_CONFIDENCE)
      ->bindValue(':medium', self::SCORE_MEDIUM_CONFIDENCE)
      ->bindValue(':medium2', self::SCORE_MEDIUM_CONFIDENCE)
      ->queryOne();

    $this->stdout(sprintf("  HIGH (>=%d, delete):  %s\n",
      self::SCORE_HIGH_CONFIDENCE,
      number_format($confidenceStats['high_confidence'] ?? 0)
    ), Console::FG_RED);
    $this->stdout(sprintf("  MEDIUM (%d-%d, review): %s\n",
      self::SCORE_MEDIUM_CONFIDENCE,
      self::SCORE_HIGH_CONFIDENCE - 1,
      number_format($confidenceStats['medium_confidence'] ?? 0)
    ), Console::FG_YELLOW);
    $this->stdout(sprintf("  LOW (1-%d, keep):       %s\n",
      self::SCORE_MEDIUM_CONFIDENCE - 1,
      number_format($confidenceStats['low_confidence'] ?? 0)
    ), Console::FG_GREEN);
    $this->stdout(sprintf("  No score:              %s\n",
      number_format($confidenceStats['no_score'] ?? 0)
    ));

    // Score distribution
    $this->stdout("\nScore Distribution:\n", Console::FG_CYAN);
    $distribution = $db->createCommand("
      SELECT
        CASE
          WHEN bot_score IS NULL OR bot_score = 0 THEN '0 (clean)'
          WHEN bot_score BETWEEN 1 AND 19 THEN '1-19'
          WHEN bot_score BETWEEN 20 AND 29 THEN '20-29'
          WHEN bot_score BETWEEN 30 AND 49 THEN '30-49'
          WHEN bot_score BETWEEN 50 AND 69 THEN '50-69'
          WHEN bot_score BETWEEN 70 AND 89 THEN '70-89'
          WHEN bot_score >= 90 THEN '90-100'
        END as score_range,
        COUNT(*) as count
      FROM analytics_sessions
      GROUP BY score_range
      ORDER BY
        CASE score_range
          WHEN '0 (clean)' THEN 0
          WHEN '1-19' THEN 1
          WHEN '20-29' THEN 2
          WHEN '30-49' THEN 3
          WHEN '50-69' THEN 4
          WHEN '70-89' THEN 5
          WHEN '90-100' THEN 6
        END
    ")->queryAll();

    foreach ($distribution as $row) {
      $this->stdout(sprintf("  %s: %s\n",
        str_pad($row['score_range'], 10),
        number_format($row['count'])
      ));
    }

    // Bot reasons breakdown (if column exists)
    if ($this->hasColumn('analytics_sessions', 'bot_reason')) {
      $this->stdout("\nTop Detection Reasons:\n", Console::FG_YELLOW);
      $reasons = $db->createCommand("
        SELECT bot_reason, COUNT(*) as count
        FROM analytics_sessions
        WHERE bot_score > 0 AND bot_reason IS NOT NULL
        GROUP BY bot_reason
        ORDER BY count DESC
        LIMIT 15
      ")->queryAll();

      foreach ($reasons as $reason) {
        $this->stdout(sprintf("  %s: %s\n",
          str_pad(substr($reason['bot_reason'], 0, 40), 40),
          number_format($reason['count'])
        ));
      }
    }

    return ExitCode::OK;
  }
}