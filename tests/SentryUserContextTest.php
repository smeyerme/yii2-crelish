<?php

/**
 * Sentry's user context must not open the PHP session. Setting it when Sentry
 * starts (every request, images included) asked the user component for the
 * identity, which opens the session; file sessions are locked per session,
 * so all images of a page were served one after another. The user is added
 * when an event is sent, and only if the identity is already loaded.
 *
 * Run with:  php tests/SentryUserContextTest.php
 */

declare(strict_types=1);

require __DIR__ . '/shortlink/bootstrap.php';

use giantbits\crelish\components\CrelishSentryComponent;
use Sentry\Event;
use Sentry\Transport\Result;
use Sentry\Transport\ResultStatus;
use Sentry\Transport\TransportInterface;

class UserContextTransport implements TransportInterface
{
    /** @var Event[] */
    public array $events = [];

    public function send(Event $event): Result
    {
        $this->events[] = $event;
        return new Result(ResultStatus::success(), $event);
    }

    public function close(?int $timeout = null): Result
    {
        return new Result(ResultStatus::success());
    }
}

/** Counts how often something opens the session. */
class CountingSession extends \yii\web\Session
{
    public int $opened = 0;
    private bool $active = false;

    public function open(): void
    {
        $this->opened++;
        $this->active = true;
    }

    public function getIsActive(): bool
    {
        return $this->active;
    }

    public function get($key, $defaultValue = null)
    {
        $this->open();
        return $defaultValue;
    }

    public function getHasSessionId(): bool
    {
        return true;   // the visitor sends a session cookie
    }
}

class UserContextIdentity implements \yii\web\IdentityInterface
{
    public string $uuid = 'a0000000-0000-4000-8000-000000000001';
    public string $username = 'admin';
    public string $email = 'admin@example.org';

    public static function findIdentity($id) { return $id === 'a0000000-0000-4000-8000-000000000001' ? new self() : null; }
    public static function findIdentityByAccessToken($token, $type = null) { return null; }
    public function getId() { return $this->uuid; }
    public function getAuthKey() { return 'k'; }
    public function validateAuthKey($authKey) { return true; }
}

function userContextApp(UserContextTransport $transport): void
{
    new \yii\web\Application([
        'id' => 'sentry-user-test',
        'basePath' => dirname(__DIR__),
        'components' => [
            'request' => ['cookieValidationKey' => 'test', 'scriptFile' => __FILE__, 'scriptUrl' => '/index.php'],
            'session' => ['class' => CountingSession::class],
            'user' => ['identityClass' => UserContextIdentity::class, 'enableSession' => true],
        ],
    ]);
    Yii::$app->user;   // instantiated, as it is by the time Sentry starts in a web request
    Yii::$app->set('crelishSentry', [
        'class' => CrelishSentryComponent::class,
        'dsn' => 'https://public@o0.ingest.sentry.io/0',
        'environment' => 'test',
        'tracesSampleRate' => 0.0,
        'profilesSampleRate' => 0.0,
        'options' => ['transport' => $transport],
    ]);
}

echo "\nStarting Sentry does not open the session\n";
$transport = new UserContextTransport();
userContextApp($transport);
Yii::$app->get('crelishSentry');
check('session not opened by Sentry start', 0, Yii::$app->session->opened);

echo "\nA loaded identity still reaches the event\n";
Yii::$app->user->setIdentity(new UserContextIdentity());
Yii::$app->get('crelishSentry')->captureMessage('with user');
\Sentry\SentrySdk::getCurrentHub()->getClient()?->flush();
$event = end($transport->events);
check('event carries the user id', 'a0000000-0000-4000-8000-000000000001', $event ? $event->getUser()?->getId() : null);

echo "\nA guest gets no user and no session\n";
$transport = new UserContextTransport();
userContextApp($transport);
Yii::$app->get('crelishSentry')->captureMessage('guest');
\Sentry\SentrySdk::getCurrentHub()->getClient()?->flush();
$event = end($transport->events);
check('guest event has no user', null, $event ? $event->getUser()?->getId() : 'no event');
check('sending the event did not open the session', 0, Yii::$app->session->opened);

shortLinkDone();
