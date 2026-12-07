<?php

/**
 * Password links for CMS accounts (CrelishPasswordLink): "Forgot password?" on the
 * login page and invitation links an editor copies from the user form.
 *
 * Run with:  php tests/PasswordLinkTest.php
 */

declare(strict_types=1);

require __DIR__ . '/shortlink/bootstrap.php';

use giantbits\crelish\components\CrelishPasswordLink as Links;

const EDITOR = 'a0000000-0000-4000-8000-000000000005';
const ADMIN = 'a0000000-0000-4000-8000-000000000009';
const WEBSITE_USER = 'a0000000-0000-4000-8000-000000000002';
const OFFLINE_EDITOR = 'a0000000-0000-4000-8000-000000000050';
const T0 = 1_800_000_000;

class LinkTestIdentity implements \yii\web\IdentityInterface
{
    public function __construct(public string $uuid, public mixed $role)
    {
    }

    public static function findIdentity($id)
    {
        return null;
    }

    public static function findIdentityByAccessToken($token, $type = null)
    {
        return null;
    }

    public function getId()
    {
        return $this->uuid;
    }

    public function getAuthKey()
    {
        return null;
    }

    public function validateAuthKey($authKey)
    {
        return false;
    }
}

/**
 * Fresh app with a user table, the migration's table and roles 5/7/9 below admin.
 */
function linkApp(?array $loggedIn = null): \yii\web\Application
{
    $mailDir = sys_get_temp_dir() . '/crelish-password-link-mail-' . getmypid();
    \yii\helpers\FileHelper::removeDirectory($mailDir);
    $app = shortLinkApp(['access' => ['minRole' => 5, 'routes' => ['user' => 7]], 'mailFrom' => ['noreply@example.test' => 'Example']], [], [
        'language' => 'en',
        'components' => [
            'mailer' => ['class' => \yii\symfonymailer\Mailer::class, 'useFileTransport' => true, 'fileTransportPath' => $mailDir],
        ],
    ]);
    $app->db->createCommand()->createTable('user', [
        'uuid' => 'varchar(36) NOT NULL PRIMARY KEY',
        'email' => 'varchar(255) NULL',
        'password' => 'varchar(255) NULL',
        'nameFirst' => 'varchar(255) NULL',
        'role' => 'integer NULL',
        'state' => 'integer NULL',
    ])->execute();
    foreach ([
        [EDITOR, 'redaktion@example.test', 5, 2],
        [ADMIN, 'admin@example.test', 9, 2],
        [WEBSITE_USER, 'member@example.test', 2, 2],
        [OFFLINE_EDITOR, 'offline@example.test', 5, 0],
    ] as [$uuid, $email, $role, $state]) {
        $app->db->createCommand()->insert('user', ['uuid' => $uuid, 'email' => $email, 'role' => $role, 'state' => $state, 'password' => 'old-hash'])->execute();
    }
    $migration = new \giantbits\crelish\migrations\m261207_120000_create_password_link_table(['db' => $app->db, 'compact' => true]);
    ob_start();
    $migration->up();
    ob_end_clean();
    if ($loggedIn !== null) {
        $app->user->setIdentity(new LinkTestIdentity(...$loggedIn));
    }

    return $app;
}

function mails(): array
{
    $dir = sys_get_temp_dir() . '/crelish-password-link-mail-' . getmypid();
    return is_dir($dir) ? array_map('file_get_contents', glob($dir . '/*.eml')) : [];
}

function tokenFrom(string $url): string
{
    parse_str((string)parse_url($url, PHP_URL_QUERY), $query);
    return $query['token'] ?? '';
}

echo "\nInvitation links\n";
linkApp();
$url = Links::invite(EDITOR, ADMIN, T0);
check('invite: an absolute link to the reset page', 1, preg_match('#^https://forum-holzbau\.test/crelish/user/reset\?token=[A-Za-z0-9_-]{43}$#', $url));
check('invite: it opens for the account', 'redaktion@example.test', Links::find(tokenFrom($url), T0)['email'] ?? null);
check('invite: and says it is an invitation', 'invite', Links::find(tokenFrom($url), T0)['purpose'] ?? null);
check('invite: valid for 7 days', true, Links::find(tokenFrom($url), T0 + 7 * 86400 - 1) !== null);
check('invite: not a second longer', null, Links::find(tokenFrom($url), T0 + 7 * 86400));
check('invite: only a fingerprint is stored', 0, (int)Yii::$app->db->createCommand('SELECT COUNT(*) FROM {{%crelish_password_link}} WHERE token_hash = :t', [':t' => tokenFrom($url)])->queryScalar());
$second = Links::invite(EDITOR, ADMIN, T0 + 60);
check('invite: a new link replaces the open one', null, Links::find(tokenFrom($url), T0 + 120));
check('invite: the new one works', true, Links::find(tokenFrom($second), T0 + 120) !== null);
check('invite: an unknown token opens nothing', null, Links::find('nope', T0));
check('invite: an empty token opens nothing', null, Links::find('', T0));

echo "\nWho can get a link\n";
linkApp();
check('eligible: website account (role 2) gets none', null, Links::invite(WEBSITE_USER, ADMIN, T0));
check('eligible: offline account gets none', null, Links::invite(OFFLINE_EDITOR, ADMIN, T0));
check('eligible: unknown account gets none', null, Links::invite('a0000000-0000-4000-8000-00000000ffff', ADMIN, T0));
$open = Links::invite(EDITOR, ADMIN, T0);
Yii::$app->db->createCommand()->update('user', ['state' => 0], ['uuid' => EDITOR])->execute();
check('eligible: an account taken offline after the invite cannot use it', null, Links::find(tokenFrom($open), T0));

echo "\nSetting the password\n";
linkApp();
$url = Links::invite(EDITOR, ADMIN, T0);
check('set: too short', ['Use at least 10 characters.'], Links::setPassword(tokenFrom($url), 'short', 'short', T0));
check('set: not repeated the same', ['The two passwords do not match.'], Links::setPassword(tokenFrom($url), 'long enough 1', 'long enough 2', T0));
check('set: a failed try keeps the link', true, Links::find(tokenFrom($url), T0) !== null);
check('set: works', true, Links::setPassword(tokenFrom($url), 'a good long password', 'a good long password', T0));
$hash = Yii::$app->db->createCommand('SELECT password FROM user WHERE uuid = :u', [':u' => EDITOR])->queryScalar();
check('set: stored as a password hash', true, Yii::$app->security->validatePassword('a good long password', $hash));
check('set: the link is used up', null, Links::find(tokenFrom($url), T0));
check('set: and refuses a second time', ['This link is no longer valid.'], Links::setPassword(tokenFrom($url), 'another long password', 'another long password', T0));
linkApp();
$a = Links::requestReset('redaktion@example.test', '198.51.100.1', T0);
$b = Links::invite(EDITOR, ADMIN, T0 + 1);
Links::setPassword(tokenFrom($b), 'a good long password', 'a good long password', T0 + 2);
check('set: every other open link of the account stops working', null, Links::find((string)$a, T0 + 3));

echo "\nForgot password\n";
linkApp();
$token = Links::requestReset('Redaktion@Example.test ', '198.51.100.1', T0);
check('forgot: an active CMS account gets a link (address case and spaces ignored)', true, is_string($token) && Links::find($token, T0) !== null);
check('forgot: it is a reset link', 'reset', Links::find($token, T0)['purpose']);
check('forgot: valid for one hour', true, Links::find($token, T0 + 3599) !== null);
check('forgot: not longer', null, Links::find($token, T0 + 3600));
check('forgot: the mail goes to the account', 1, count(mails()));
check('forgot: addressed to the account', 1, preg_match('/^To: redaktion@example\.test/mi', mails()[0]));
check('forgot: in the language of the page (en)', 1, preg_match('/^Subject: Reset your password/mi', mails()[0]));
check('forgot: the mail carries the link', 1, substr_count(quoted_printable_decode(mails()[0]), Links::url($token)));
check('forgot: sender from params', 1, preg_match('/^From: .*noreply@example\.test/mi', mails()[0]));
check('forgot: unknown address, no link', null, Links::requestReset('nobody@example.test', '198.51.100.1', T0));
check('forgot: website account, no link', null, Links::requestReset('member@example.test', '198.51.100.1', T0));
check('forgot: offline account, no link', null, Links::requestReset('offline@example.test', '198.51.100.1', T0));
check('forgot: a non-string address, no link', null, Links::requestReset(['redaktion@example.test'], '198.51.100.1', T0));
check('forgot: no mail for any of them', 1, count(mails()));
linkApp();
Yii::$app->language = 'de';
Links::requestReset('redaktion@example.test', '198.51.100.1', T0);
check('forgot: asked on a German page, the mail is German', 1, preg_match('/^Subject: (=\?utf-8\?Q\?)?Passwort/mi', mails()[0] ?? ''));

echo "\nForgot password: limits\n";
linkApp();
$issued = 0;
for ($i = 0; $i < 5; $i++) {
    $issued += Links::requestReset('redaktion@example.test', '198.51.100.' . $i, T0 + $i) !== null ? 1 : 0;
}
check('limit: 3 links per account and hour', 3, $issued);
check('limit: then again after an hour', true, Links::requestReset('redaktion@example.test', '198.51.100.9', T0 + 3601) !== null);
linkApp();
Yii::$app->db->createCommand()->insert('user', ['uuid' => 'a0000000-0000-4000-8000-0000000000b1', 'email' => 'b1@example.test', 'role' => 7, 'state' => 2])->execute();
$issued = 0;
for ($i = 0; $i < 12; $i++) {
    $issued += Links::requestReset($i % 2 ? 'redaktion@example.test' : 'b1@example.test', '198.51.100.1', T0 + $i) !== null ? 1 : 0;
}
check('limit: at most 6 links per IP address and hour (both accounts under their own limit)', 6, $issued);

echo "\nWho may make an invitation link\n";
linkApp([ADMIN, 9]);
check('may: admin for an admin', true, Links::mayInvite(ADMIN));
linkApp(['a0000000-0000-4000-8000-0000000000c7', 7]);
check('may: Kernteam for Redaktion', true, Links::mayInvite(EDITOR));
check('may: Kernteam not for an admin', false, Links::mayInvite(ADMIN));
linkApp(['a0000000-0000-4000-8000-0000000000c5', 5]);
check('may: Redaktion not at all (no access to users)', false, Links::mayInvite(EDITOR));
linkApp();
check('may: guest not at all', false, Links::mayInvite(EDITOR));

echo "\nTexts for the French and Spanish editors ship with Crelish\n";
linkApp();
check('fr: forgot link', "Mot de passe oublié\u{00A0}?", Yii::t('crelish', 'Forgot password?', [], 'fr'));
check('es: invitation card', 'Enlace de invitación', Yii::t('crelish', 'Invitation link', [], 'es'));
foreach (['de', 'fr', 'es'] as $lang) {
    $file = require dirname(__DIR__) . "/messages/$lang/crelish.php";
    foreach (['Forgot password?', 'Reset your password', 'Invitation link', 'Create link', 'Valid until {date}', 'Use at least {n} characters.'] as $key) {
        check("$lang: has '$key'", true, isset($file[$key]) && $file[$key] !== '');
    }
    check("$lang: placeholders kept", true, str_contains($file['Valid until {date}'], '{date}') && str_contains($file['Use at least {n} characters.'], '{n}'));
}

shortLinkDone();
