<?php

namespace giantbits\crelish\components;

use Sentry;
use Yii;
use yii\base\Component;
use yii\web\HttpException;

/**
 * Crelish Sentry Component for error tracking and monitoring
 *
 * This component integrates Sentry.io error tracking into Crelish CMS.
 * It can be activated via environment variables:
 * - SENTRY_DSN: The Sentry project DSN
 * - SENTRY_ENVIRONMENT: Environment name (set dev in local .env files)
 * - CRELISH_USE_SENTRY: Optional boolean to enable/disable (defaults to checking for DSN)
 *
 * Configuration in params.php:
 * - crelish.sentry_enabled: Boolean to enable/disable Sentry
 * - crelish.sentry_dsn: The Sentry DSN (can also come from env)
 * - crelish.sentry_environment: Environment name (SENTRY_ENVIRONMENT in .env wins; defaults to YII_ENV)
 * - crelish.sentry_sample_rate: Sample rate for performance monitoring (0.0-1.0)
 */
class CrelishSentryComponent extends Component
{
  /**
   * @var string|null Sentry DSN
   */
  public $dsn;

  /**
   * @var string Environment name for Sentry
   */
  public $environment;

  /**
   * @var bool Whether Sentry is enabled
   */
  public $enabled = true;

  /**
   * @var float Sample rate for performance monitoring (0.0 to 1.0)
   */
  public $tracesSampleRate = 0.1;

  /**
   * @var float Sample rate for profiling (0.0 to 1.0)
   */
  public $profilesSampleRate = 0.1;

  /**
   * @var array Additional Sentry configuration options
   */
  public $options = [];

  /**
   * @var array HTTP status codes to ignore (won't be sent to Sentry)
   */
  public $ignoreHttpCodes = [404];

  /**
   * @var bool Whether HTTP client errors (4xx) stay out of Sentry. A missing page, a
   * GET on a POST-only endpoint or a forbidden page is the visitor's request, answered
   * correctly, not a problem with the site. Server errors (5xx) always count.
   */
  public $ignoreClientErrors = true;

  /**
   * @var bool Whether Sentry has been initialized
   */
  private $initialized = false;

  /**
   * @var \WeakMap|null Exceptions already sent, so the error handler and the log target
   * (Yii logs every uncaught exception) do not report the same one twice
   */
  private ?\WeakMap $captured = null;

  /**
   * @inheritdoc
   */
  public function init(): void
  {
    parent::init();

    // Check if Sentry should be enabled
    if (!$this->shouldEnable()) {
      return;
    }

    // Get DSN from various sources
    $this->dsn = $this->getDsn();

    if (empty($this->dsn)) {
      Yii::warning('Sentry DSN not provided, disabling Sentry', 'crelish.sentry');
      return;
    }

    // Set default environment
    if (empty($this->environment)) {
      $this->environment = self::defaultEnvironment();
    }

    $this->initializeSentry();
  }

  /**
   * The environment events carry when none is configured: SENTRY_ENVIRONMENT from .env,
   * then params crelish.sentry_environment, then YII_ENV. The .env value comes first so
   * a local installation reports as dev even with debug off, where YII_ENV is prod.
   */
  public static function defaultEnvironment(): string
  {
    $env = $_ENV['SENTRY_ENVIRONMENT'] ?? getenv('SENTRY_ENVIRONMENT');
    if (is_string($env) && $env !== '') {
      return $env;
    }

    $params = Yii::$app->params['crelish']['sentry_environment'] ?? null;
    if (is_string($params) && $params !== '') {
      return $params;
    }

    return defined('YII_ENV') ? YII_ENV : 'production';
  }

  /**
   * Initialize Sentry with configuration
   */
  private function initializeSentry(): void
  {
    try {
      $config = array_merge([
        'dsn' => $this->dsn,
        'environment' => $this->environment,
        'traces_sample_rate' => $this->tracesSampleRate,
        'profiles_sample_rate' => $this->profilesSampleRate,
        'send_default_pii' => false, // Don't send personally identifiable information
        'attach_stacktrace' => true,
        'context_lines' => 5,
        'before_send' => [$this, 'beforeSend'],
      ], $this->options);

      // CrelishSentryErrorHandler already reports warnings, uncaught exceptions and
      // fatal errors. The SDK's own listeners would wrap it and report each one again.
      if (!array_key_exists('integrations', $this->options) && Yii::$app !== null
        && Yii::$app->getErrorHandler() instanceof CrelishSentryErrorHandler) {
        $config['integrations'] = static fn(array $integrations): array => array_values(array_filter(
          $integrations,
          static fn($integration): bool => !$integration instanceof Sentry\Integration\ErrorListenerIntegration
            && !$integration instanceof Sentry\Integration\ExceptionListenerIntegration
            && !$integration instanceof Sentry\Integration\FatalErrorListenerIntegration
        ));
      }

      Sentry\init($config);
      $this->initialized = true;
      // The user is added in beforeSend(), not here: asking the user component
      // for the identity opens the PHP session, on every request (images
      // included), and file sessions are locked per session.

      Yii::info('Sentry initialized successfully', 'crelish.sentry');
    } catch (\Exception $e) {
      Yii::error('Failed to initialize Sentry: ' . $e->getMessage(), 'crelish.sentry');
    }
  }

  /**
   * Check if Sentry should be enabled
   *
   * @return bool
   */
  private function shouldEnable(): bool
  {
    // Check environment variable
    $envEnabled = $_ENV['CRELISH_USE_SENTRY'] ?? null;
    if ($envEnabled !== null) {
      return filter_var($envEnabled, FILTER_VALIDATE_BOOLEAN);
    }

    // Check params configuration
    $paramsEnabled = Yii::$app->params['crelish']['sentry_enabled'] ?? null;
    if ($paramsEnabled !== null) {
      return (bool)$paramsEnabled;
    }

    // Check if enabled property is set
    if (!$this->enabled) {
      return false;
    }

    // Default: enable if DSN is available
    return !empty($this->getDsn());
  }

  /**
   * Get DSN from various sources
   *
   * @return string|null
   */
  private function getDsn(): ?string
  {
    // Check if already set
    if (!empty($this->dsn)) {
      return $this->dsn;
    }

    // Check environment variable
    $envDsn = $_ENV['SENTRY_DSN'] ?? getenv('SENTRY_DSN');
    if (!empty($envDsn)) {
      return $envDsn;
    }

    // Check params configuration
    $paramsDsn = Yii::$app->params['crelish']['sentry_dsn'] ?? null;
    if (!empty($paramsDsn)) {
      return $paramsDsn;
    }

    return null;
  }

  /**
   * Set user context for Sentry
   */
  /**
   * The identity only if the request has loaded it anyway (an admin page);
   * never loads it, because that would open the session.
   */
  private function loadedIdentity(): ?\yii\web\IdentityInterface
  {
    if (!Yii::$app->has('user', true)) {
      return null;
    }
    try {
      return Yii::$app->user->getIdentity(false);
    } catch (\Throwable $e) {
      return null;
    }
  }

  /**
   * Capture an exception
   *
   * @param \Throwable $exception
   * @return string|null Event ID
   */
  public function captureException(\Throwable $exception): ?string
  {

    if (!$this->initialized) {
      return null;
    }

    // Check if we should ignore this exception
    if ($this->shouldIgnoreException($exception)) {
      return null;
    }

    $this->captured ??= new \WeakMap();
    if (isset($this->captured[$exception])) {
      return null;
    }
    $this->captured[$exception] = true;

    // The SDK returns an EventId object; this method promises its string form.
    // Catch \Throwable: a failing capture must never break the caller.
    try {
      $eventId = Sentry\captureException($exception);
      return $eventId !== null ? (string)$eventId : null;
    } catch (\Throwable $e) {
      Yii::error('Failed to capture exception in Sentry: ' . $e->getMessage(), 'crelish.sentry');
      return null;
    }
  }

  /**
   * Capture a message
   *
   * @param string $message
   * @param string $level
   * @return string|null Event ID
   */
  public function captureMessage(string $message, string $level = 'info'): ?string
  {

    if (!$this->initialized) {
      return null;
    }

    // The SDK wants a Severity object, not the level name.
    try {
      $eventId = Sentry\captureMessage($message, new Sentry\Severity($this->mapLogLevel($level)));
      return $eventId !== null ? (string)$eventId : null;
    } catch (\Throwable $e) {
      Yii::error('Failed to capture message in Sentry: ' . $e->getMessage(), 'crelish.sentry');
      return null;
    }
  }

  /**
   * Add breadcrumb
   *
   * @param string $message
   * @param string $category
   * @param string $level
   * @param array $data
   */
  public function addBreadcrumb(string $message, string $category = 'default', string $level = 'info', array $data = []): void
  {
    if (!$this->initialized) {
      return;
    }

    try {
      Sentry\addBreadcrumb([
        'message' => $message,
        'category' => $category,
        'level' => $this->mapLogLevel($level),
        'data' => $data,
        'timestamp' => time(),
      ]);
    } catch (\Exception $e) {
      // Ignore breadcrumb errors
    }
  }

  /**
   * Set tag
   *
   * @param string $key
   * @param string $value
   */
  public function setTag(string $key, string $value): void
  {
    if (!$this->initialized) {
      return;
    }

    try {
      Sentry\configureScope(function (Sentry\State\Scope $scope) use ($key, $value) {
        $scope->setTag($key, $value);
      });
    } catch (\Exception $e) {
      // Ignore tag errors
    }
  }

  /**
   * Set extra context
   *
   * @param string $key
   * @param mixed $value
   */
  public function setExtra(string $key, $value): void
  {
    if (!$this->initialized) {
      return;
    }

    try {
      Sentry\configureScope(function (Sentry\State\Scope $scope) use ($key, $value) {
        $scope->setExtra($key, $value);
      });
    } catch (\Exception $e) {
      // Ignore extra context errors
    }
  }

  /**
   * Check if we should ignore an exception
   *
   * @param \Throwable $exception
   * @return bool
   */
  private function shouldIgnoreException(\Throwable $exception): bool
  {
    // Ignore HTTP exceptions with certain status codes
    if ($exception instanceof HttpException) {
      return ($this->ignoreClientErrors && $exception->statusCode >= 400 && $exception->statusCode < 500)
        || in_array($exception->statusCode, $this->ignoreHttpCodes);
    }

    return false;
  }

  /**
   * Before send callback to filter events
   *
   * @param Sentry\Event $event
   * @param Sentry\EventHint|null $hint
   * @return Sentry\Event|null
   */
  public function beforeSend(Sentry\Event $event, ?Sentry\EventHint $hint = null): ?Sentry\Event
  {
    // Add Crelish-specific context
    $event->setTag('cms', 'crelish');
    $event->setTag('yii_version', Yii::getVersion());

    if (isset(Yii::$app->params['crelish']['version'])) {
      $event->setTag('crelish_version', Yii::$app->params['crelish']['version']);
    }

    $identity = $this->loadedIdentity();
    if ($identity !== null && $event->getUser() === null) {
      $event->setUser(Sentry\UserDataBag::createFromArray([
        'id' => (string)($identity->uuid ?? $identity->getId()),
        'username' => $identity->username ?? null,
        'email' => $identity->email ?? null,
      ]));
    }

    // Add request information if available
    if (isset(Yii::$app->request) && !Yii::$app->request instanceof \yii\console\Request) {
      try {
        $request = Yii::$app->request;
        $extras = $event->getExtra();
        $extras['request_method'] = $request->method;
        $extras['request_url'] = $request->absoluteUrl;
        $extras['user_agent'] = $request->userAgent;
        $extras['user_ip'] = $request->userIP;
        $event->setExtra($extras);
      } catch (\Exception $e) {
        // Ignore request context errors
      }
    }

    return $event;
  }

  /**
   * Map Yii log level to Sentry level
   *
   * @param string $level
   * @return string
   */
  private function mapLogLevel(string $level): string
  {
    $mapping = [
      'error' => 'error',
      'warning' => 'warning',
      'info' => 'info',
      'trace' => 'debug',
      'profile' => 'debug',
    ];

    return $mapping[$level] ?? 'info';
  }

  /**
   * Check if Sentry is initialized and ready
   *
   * @return bool
   */
  public function isInitialized(): bool
  {
    return $this->initialized;
  }
}