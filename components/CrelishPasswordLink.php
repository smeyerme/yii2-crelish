<?php

namespace giantbits\crelish\components;

use Yii;
use yii\db\Query;
use yii\helpers\Url;

/**
 * One-time links to set the password of a CMS account.
 *
 * - "Forgot password?" on the login page mails a reset link, valid for one hour.
 * - The user form makes an invitation link, valid for 7 days, that the editor copies
 *   into their own mail; nothing is sent.
 *
 * Only active accounts (state 2) whose role may use the admin (CrelishAccess::minRole())
 * get links. The table holds a SHA-256 fingerprint of each link, never the link. A new
 * link replaces the account's open ones; setting the password ends all of them.
 *
 * The reset mail is written in the language of the page it was requested on. Sender:
 * params crelish.mailFrom, else params senderEmail, else noreply@<host>.
 */
final class CrelishPasswordLink
{
  public const TABLE = '{{%crelish_password_link}}';
  public const RESET_TTL = 3600;
  public const INVITE_TTL = 7 * 86400;
  public const MAX_RESETS_PER_ACCOUNT = 3;
  public const MAX_RESETS_PER_IP = 6;
  public const MIN_PASSWORD_LENGTH = 10;

  /**
   * Makes an invitation link for the account, or null if it cannot get one.
   */
  public static function invite(string $userUuid, ?string $createdBy = null, ?int $now = null): ?string
  {
    $user = self::eligibleUser(['uuid' => $userUuid]);
    if ($user === null) {
      return null;
    }

    return self::url(self::issue($user['uuid'], 'invite', self::INVITE_TTL, $now ?? time(), $createdBy, null));
  }

  /**
   * "Forgot password?": mails a reset link to an active CMS account with this address.
   * Returns the token for tests; callers must show the same answer either way.
   */
  public static function requestReset(mixed $email, ?string $ip, ?int $now = null): ?string
  {
    if (!is_string($email) || trim($email) === '') {
      return null;
    }
    $now ??= time();
    $user = self::eligibleUser(['LOWER(email)' => mb_strtolower(trim($email))]);
    if ($user === null) {
      return null;
    }

    $since = $now - 3600;
    $perAccount = (new Query())->from(self::TABLE)
      ->where(['user_uuid' => $user['uuid'], 'purpose' => 'reset'])->andWhere(['>', 'created_at', $since])->count('*', self::db());
    $perIp = $ip === null ? 0 : (new Query())->from(self::TABLE)
      ->where(['created_ip' => $ip, 'purpose' => 'reset'])->andWhere(['>', 'created_at', $since])->count('*', self::db());
    if ($perAccount >= self::MAX_RESETS_PER_ACCOUNT || $perIp >= self::MAX_RESETS_PER_IP) {
      Yii::warning('Password reset limit reached for ' . $user['uuid'] . ' from ' . $ip, __METHOD__);
      return null;
    }

    $token = self::issue($user['uuid'], 'reset', self::RESET_TTL, $now, null, $ip);
    self::sendResetMail($user, self::url($token));

    return $token;
  }

  /**
   * The account behind an open, unexpired link, or null.
   *
   * @return array{uuid: string, email: string, purpose: string}|null
   */
  public static function find(string $token, ?int $now = null): ?array
  {
    if ($token === '') {
      return null;
    }
    $link = (new Query())->from(self::TABLE)
      ->where(['token_hash' => hash('sha256', $token), 'used_at' => null])
      ->andWhere(['>', 'expires_at', $now ?? time()])
      ->one(self::db());
    if (!$link) {
      return null;
    }
    $user = self::eligibleUser(['uuid' => $link['user_uuid']]);

    return $user === null ? null : $user + ['purpose' => $link['purpose']];
  }

  /**
   * Sets the password through a link.
   *
   * @return true|string[] true, or the messages to show
   */
  public static function setPassword(string $token, mixed $password, mixed $repeat, ?int $now = null): bool|array
  {
    $now ??= time();
    $user = self::find($token, $now);
    if ($user === null) {
      return [Yii::t('crelish', 'This link is no longer valid.')];
    }
    if (!is_string($password) || mb_strlen($password) < self::MIN_PASSWORD_LENGTH) {
      return [Yii::t('crelish', 'Use at least {n} characters.', ['n' => self::MIN_PASSWORD_LENGTH])];
    }
    if (!is_string($repeat) || !hash_equals($password, $repeat)) {
      return [Yii::t('crelish', 'The two passwords do not match.')];
    }

    $db = self::db();
    $transaction = $db->beginTransaction();
    try {
      $db->createCommand()->update('{{%user}}', [
        'password' => Yii::$app->getSecurity()->generatePasswordHash($password),
      ], ['uuid' => $user['uuid']])->execute();
      $db->createCommand()->update(self::TABLE, ['used_at' => $now], ['user_uuid' => $user['uuid'], 'used_at' => null])->execute();
      $transaction->commit();
    } catch (\Throwable $e) {
      $transaction->rollBack();
      throw $e;
    }
    Yii::info('Password set through a ' . $user['purpose'] . ' link for ' . $user['uuid'], __METHOD__);

    return true;
  }

  /**
   * Whether the logged-in user may make an invitation link for this account: they may
   * open the user administration and manage the account's role.
   */
  public static function mayInvite(string $userUuid): bool
  {
    if (Yii::$app->user->isGuest || !CrelishAccess::canAccess('user/update')) {
      return false;
    }
    $role = (new Query())->select('role')->from('{{%user}}')->where(['uuid' => $userUuid])->scalar(self::db());

    return $role !== false && CrelishAccess::mayManageUser($role);
  }

  public static function url(string $token): string
  {
    return Url::to(['/crelish/user/reset', 'token' => $token], true);
  }

  private static function issue(string $userUuid, string $purpose, int $ttl, int $now, ?string $createdBy, ?string $ip): string
  {
    $token = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
    $db = self::db();
    // A new link replaces the account's open ones; old rows go after 30 days.
    $db->createCommand()->update(self::TABLE, ['used_at' => $now], ['user_uuid' => $userUuid, 'used_at' => null])->execute();
    $db->createCommand()->delete(self::TABLE, ['<', 'expires_at', $now - 30 * 86400])->execute();
    $db->createCommand()->insert(self::TABLE, [
      'token_hash' => hash('sha256', $token),
      'user_uuid' => $userUuid,
      'purpose' => $purpose,
      'created_at' => $now,
      'expires_at' => $now + $ttl,
      'created_by' => $createdBy,
      'created_ip' => $ip,
    ])->execute();

    return $token;
  }

  private static function eligibleUser(array $condition): ?array
  {
    $user = (new Query())->select(['uuid', 'email', 'role', 'state'])->from('{{%user}}')->where($condition)->one(self::db());
    if (!$user || (int)$user['state'] !== CrelishUser::STATE_ACTIVE || !is_numeric($user['role'])
      || (int)$user['role'] < CrelishAccess::minRole() || empty($user['email'])) {
      return null;
    }

    return ['uuid' => $user['uuid'], 'email' => $user['email']];
  }

  private static function sendResetMail(array $user, string $url): void
  {
    $language = Yii::$app->language;
    $host = Yii::$app->request instanceof \yii\web\Request ? Yii::$app->request->hostName : '';
    $t = static fn(string $message, array $params = []): string => Yii::t('crelish', $message, $params, $language);

    $body = $t('Hello') . "\n\n"
      . $t('Someone, probably you, asked for a new password for your account on {site}. Open this link to choose one. It works once and for one hour:', ['site' => $host]) . "\n\n"
      . $url . "\n\n"
      . $t('If you did not ask for this, ignore this email. Your password stays as it is.') . "\n";

    try {
      $sent = Yii::$app->mailer->compose()
        ->setFrom(self::sender($host))
        ->setTo($user['email'])
        ->setSubject($t('Reset your password'))
        ->setTextBody($body)
        ->send();
      if (!$sent) {
        Yii::error('Password reset mail not sent for ' . $user['uuid'], __METHOD__);
      }
    } catch (\Throwable $e) {
      Yii::error('Password reset mail failed for ' . $user['uuid'] . ': ' . $e->getMessage(), __METHOD__);
    }
  }

  private static function sender(string $host): string|array
  {
    $params = Yii::$app->params;

    return $params['crelish']['mailFrom'] ?? $params['senderEmail'] ?? ('noreply@' . ($host !== '' ? preg_replace('/^www\./', '', $host) : 'localhost'));
  }

  private static function db(): \yii\db\Connection
  {
    return Yii::$app->db;
  }
}
