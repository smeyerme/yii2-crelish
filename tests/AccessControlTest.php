<?php

/**
 * Admin access control: the CrelishBaseController guard, public exemptions,
 * admin controllers outside CrelishBaseController, translation/docs path
 * checks and the API module.
 *
 * Run with:  php tests/AccessControlTest.php
 */

declare(strict_types=1);

require __DIR__ . '/shortlink/bootstrap.php';

use giantbits\crelish\components\CrelishAccess;
use giantbits\crelish\components\CrelishBaseController;

/**
 * Logged-in user stub with a role
 */
class AccessTestIdentity implements \yii\web\IdentityInterface
{
    public string $uuid = 'a0000000-0000-4000-8000-000000000001';

    public function __construct(public mixed $role)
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

class AccessTestAssetManager extends \yii\web\AssetManager
{
    public function getBundle($name, $publish = true)
    {
        return new \yii\web\AssetBundle();
    }
}

$root = sys_get_temp_dir() . '/crelish-access-test-' . getmypid();
@mkdir($root . '/workspace/elements', 0777, true);
@mkdir($root . '/web', 0777, true);
@mkdir($root . '/runtime', 0777, true);
@mkdir($root . '/messages/de', 0777, true);
file_put_contents($root . '/workspace/elements/user.json', '{"key":"user","fields":[]}');
file_put_contents($root . '/messages/de/app.php', "<?php\nreturn ['Hello' => 'Hallo'];\n");
register_shutdown_function(static function () use ($root): void {
    \yii\helpers\FileHelper::removeDirectory($root);
});

/**
 * Fresh app, optionally logged in with a role (null = guest).
 */
function accessApp(mixed $role = null, array $server = [], array $params = []): \yii\web\Application
{
    global $root;

    // shortLinkApp() merges into $_SERVER; drop headers of earlier scenarios
    unset($_SERVER['HTTP_X_REQUESTED_WITH'], $_SERVER['HTTP_ACCEPT'], $_SERVER['HTTP_AUTHORIZATION']);
    $_POST = [];

    $app = shortLinkApp($params, $server, [
        'basePath' => $root,
        'vendorPath' => dirname(__DIR__) . '/vendor',
        'components' => [
            // as configured by config/ComponentsConfig.php
            'user' => ['loginUrl' => ['crelish/user/login']],
            // controllers register asset bundles in init(); nothing to publish here
            'assetManager' => ['class' => AccessTestAssetManager::class],
        ],
    ]);
    Yii::setAlias('@webroot', $root . '/web');
    Yii::setAlias('@workspace', $root . '/workspace');

    if ($role !== null) {
        $app->user->setIdentity(new AccessTestIdentity($role));
    }

    return $app;
}

/**
 * Run the controller's beforeAction for one action.
 *
 * @return array{0: bool|string, 1: int, 2: ?string} result (or exception class), status code, Location header
 */
function runGuard(string $class, string $id, string $actionId): array
{
    try {
        $controller = new $class($id, Yii::$app);
        $action = $controller->createAction($actionId);

        if ($action === null) {
            return ['no such action', 0, null];
        }

        $controller->action = $action;
        $result = $controller->beforeAction($action);
    } catch (\Throwable $e) {
        $result = get_class($e) . ': ' . $e->getMessage();
    }

    return [$result, Yii::$app->response->statusCode, Yii::$app->response->headers->get('Location')];
}

$representative = [
    'Page update' => [\giantbits\crelish\controllers\PageController::class, 'page', 'update'],
    'Translation save' => [\giantbits\crelish\controllers\TranslationController::class, 'translation', 'save'],
    'Asset api-delete' => [\giantbits\crelish\controllers\AssetController::class, 'asset', 'api-delete'],
    'Asset api-upload' => [\giantbits\crelish\controllers\AssetController::class, 'asset', 'api-upload'],
    'Analytics export' => [\giantbits\crelish\controllers\AnalyticsController::class, 'analytics', 'export'],
    'Content api-get' => [\giantbits\crelish\controllers\ContentController::class, 'content', 'api-get'],
    'Newsletter publish' => [\giantbits\crelish\controllers\NewsletterController::class, 'newsletter', 'publish'],
];

echo "Guests are stopped\n";
foreach ($representative as $name => [$class, $id, $actionId]) {
    accessApp();
    [$result, $status, $location] = runGuard($class, $id, $actionId);
    check("guest: $name does not run", false, $result);
    check("guest: $name redirects to the login form", true, $status === 302 && str_contains((string)$location, 'crelish/user/login'));
}

echo "\nGuest AJAX/JSON requests get a 403\n";
accessApp(null, ['HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest']);
[$result, $status, $location] = runGuard(\giantbits\crelish\controllers\AssetController::class, 'asset', 'api-delete');
check('ajax guest: asset api-delete does not run', false, $result);
check('ajax guest: 403', 403, $status);
check('ajax guest: no redirect', null, $location);
accessApp(null, ['HTTP_ACCEPT' => 'application/json']);
[$result, $status] = runGuard(\giantbits\crelish\controllers\ContentController::class, 'content', 'api-get');
check('json guest: content api-get does not run', false, $result);
check('json guest: 403', 403, $status);

echo "\nUsers without the admin role are stopped\n";
foreach ($representative as $name => [$class, $id, $actionId]) {
    accessApp(1);
    [$result, $status, $location] = runGuard($class, $id, $actionId);
    check("role 1: $name does not run", false, $result);
    check("role 1: $name redirects home", true, $status === 302 && !str_contains((string)$location, 'login'));
}
accessApp(8, ['HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest']);
[$result, $status] = runGuard(\giantbits\crelish\controllers\AssetController::class, 'asset', 'api-upload');
check('ajax role 8: asset api-upload does not run', false, $result);
check('ajax role 8: 403', 403, $status);

echo "\nAdmins pass\n";
foreach ($representative as $name => [$class, $id, $actionId]) {
    accessApp(9);
    [$result, $status] = runGuard($class, $id, $actionId);
    check("admin: $name runs", true, $result);
    check("admin: $name is not redirected", 200, $status);
}
accessApp('9');
check('admin role as string passes', true, CrelishAccess::isAdmin());

echo "\nPublic routes stay public\n";
$public = [
    'asset glide' => [\giantbits\crelish\controllers\AssetController::class, 'asset', 'glide'],
    'asset download' => [\giantbits\crelish\controllers\AssetController::class, 'asset', 'download'],
    'user login' => [\giantbits\crelish\controllers\UserController::class, 'user', 'login'],
    'user logout' => [\giantbits\crelish\controllers\UserController::class, 'user', 'logout'],
    'user forgot' => [\giantbits\crelish\controllers\UserController::class, 'user', 'forgot'],
    'user reset' => [\giantbits\crelish\controllers\UserController::class, 'user', 'reset'],
    'track click' => [\giantbits\crelish\controllers\TrackController::class, 'track', 'click'],
];
foreach ($public as $name => [$class, $id, $actionId]) {
    accessApp();
    [$result, $status] = runGuard($class, $id, $actionId);
    check("guest: $name runs", true, $result);
    check("guest: $name is not redirected", 200, $status);
}
accessApp(null, ['HTTP_ACCEPT_LANGUAGE' => 'fr-CH,fr;q=0.9,en;q=0.5'], ['languages' => ['de', 'en', 'fr', 'es']]);
runGuard(\giantbits\crelish\controllers\UserController::class, 'user', 'reset');
check('signed out: the password page follows the browser language', 'fr', Yii::$app->language);
accessApp(null, ['HTTP_ACCEPT_LANGUAGE' => 'ja'], ['languages' => ['de', 'en', 'fr', 'es']]);
runGuard(\giantbits\crelish\controllers\UserController::class, 'user', 'forgot');
check('signed out: an unknown browser language gets the first CMS language', 'de', Yii::$app->language);
accessApp(null, ['HTTP_ACCEPT_LANGUAGE' => 'fr'], ['languages' => ['de', 'en', 'fr', 'es']]);
runGuard(\giantbits\crelish\controllers\PageController::class, 'page', 'index');
check('signed out: other pages keep the default language', 'de', Yii::$app->language);
accessApp(1);
[$result] = runGuard(\giantbits\crelish\controllers\UserController::class, 'user', 'logout');
check('role 1: user logout runs', true, $result);
check('public routes are listed in one place', ['user/login', 'user/logout', 'user/forgot', 'user/reset', 'asset/glide', 'asset/download', 'track/click'], array_keys(CrelishAccess::PUBLIC_ROUTES));

echo "\nPublic media never ask for the identity (no session, no session lock)\n";
// Asking for the identity (isGuest, getIdentity) starts the PHP session. File
// sessions are locked per session, so a page whose images all go through glide
// would load them one after another. glide/download must never ask for it.
class AccessTestRecordingUser extends \yii\web\User
{
    public bool $identityRequested = false;

    public function getIdentity($autoRenew = true)
    {
        $this->identityRequested = true;
        return parent::getIdentity($autoRenew);
    }
}
$recordingUser = fn() => Yii::$app->set('user', [
    'class' => AccessTestRecordingUser::class,
    'identityClass' => AccessTestIdentity::class,
    'enableSession' => false,
    'loginUrl' => ['crelish/user/login'],
]);
foreach (['glide', 'download'] as $actionId) {
    accessApp();
    $recordingUser();
    Yii::$app->requestedRoute = "crelish/asset/$actionId"; // as the router sets it before the controller exists
    runGuard(\giantbits\crelish\controllers\AssetController::class, 'asset', $actionId);
    check("guest: asset $actionId never asks for the identity", false, Yii::$app->user->identityRequested);
}
accessApp();
$recordingUser();
Yii::$app->requestedRoute = 'crelish/asset/index';
runGuard(\giantbits\crelish\controllers\AssetController::class, 'asset', 'index');
check('guest: asset index (admin) still asks for the identity', true, Yii::$app->user->identityRequested);

echo "\nAsset API is not open to guests\n";
accessApp();
$guestActions = [];
foreach ((new \giantbits\crelish\controllers\AssetController('asset', Yii::$app))->behaviors()['access']['rules'] as $rule) {
    if (in_array('?', $rule['roles'] ?? [], true)) {
        $guestActions = array_merge($guestActions, $rule['actions'] ?? ['*']);
    }
}
sort($guestActions);
check('asset: only glide and download allow guests', ['download', 'glide'], $guestActions);

echo "\nTranslation save only writes existing message files of allowed languages\n";
/**
 * @return string 'ok' or the exception class
 */
function saveTranslations(string $language, array $translations): string
{
    accessApp(9, ['REQUEST_METHOD' => 'POST'], ['languages' => ['de', 'fr']]);
    Yii::$app->request->setBodyParams(['Translations' => $translations]);
    $controller = new \giantbits\crelish\controllers\TranslationController('translation', Yii::$app);

    try {
        $controller->actionSave($language);
        return 'ok';
    } catch (\Throwable $e) {
        return get_class($e);
    }
}

$bad = \yii\web\BadRequestHttpException::class;
check('valid language and category is saved', 'ok', saveTranslations('de', ['app' => ['Hello' => 'Servus']]));
check('saved file has the new value', ['Hello' => 'Servus'], include $root . '/messages/de/app.php');
check('language traversal is rejected', $bad, saveTranslations('../../config', ['app' => ['x' => 'y']]));
check('language traversal writes nothing', false, file_exists($root . '/config/app.php'));
check('language outside the configured languages is rejected', $bad, saveTranslations('xx', ['app' => ['x' => 'y']]));
check('category traversal is rejected', $bad, saveTranslations('de', ['../../web/shell' => ['x' => '<?php echo 1;']]));
check('category traversal writes nothing', false, file_exists($root . '/web/shell.php'));
check('category with a dot is rejected', $bad, saveTranslations('de', ['app.php' => ['x' => 'y']]));
check('unknown category is rejected', $bad, saveTranslations('de', ['newcategory' => ['x' => 'y']]));
check('unknown category writes nothing', false, file_exists($root . '/messages/de/newcategory.php'));
check('allowed language without message files is rejected', $bad, saveTranslations('fr', ['app' => ['x' => 'y']]));
check('non-array translations are rejected', $bad, saveTranslations('de', ['app' => 'oops']));
check('nothing was changed by the rejected requests', ['Hello' => 'Servus'], include $root . '/messages/de/app.php');

accessApp(9, [], ['languages' => ['de']]);
$controller = new \giantbits\crelish\controllers\TranslationController('translation', Yii::$app);
try {
    $controller->actionIndex('../../config');
    $result = 'ok';
} catch (\Throwable $e) {
    $result = get_class($e);
}
check('translation index rejects a traversal language', $bad, $result);
$rules = $controller->behaviors()['access']['rules'] ?? [];
check('translation controller has an AccessControl rule for logged-in users', true, ($controller->behaviors()['access']['class'] ?? null) === \yii\filters\AccessControl::class && in_array(['allow' => true, 'roles' => ['@']], $rules, true));

echo "\nAdmin controllers outside CrelishBaseController\n";
$target = [\giantbits\crelish\controllers\ContentTargetController::class, 'content-target', 'search'];
accessApp();
[$result] = runGuard(...$target);
check('content-target: guest is stopped', true, $result !== true);
accessApp(1);
[$result] = runGuard(...$target);
check('content-target: role 1 is forbidden', \yii\web\ForbiddenHttpException::class, strtok((string)$result, ':'));
accessApp(9);
[$result] = runGuard(...$target);
check('content-target: admin passes', true, $result);
check('adminRule requires login', ['@'], CrelishAccess::adminRule()['roles']);

echo "\nDocumentation pages stay inside the docs directory\n";
accessApp(9);
$docs = new \giantbits\crelish\controllers\DocumentationController('documentation', Yii::$app);
$docsDir = dirname(__DIR__) . '/docs';
check('docs: a page resolves to its file', realpath($docsDir . '/getting-started.md'), $docs->docFile('getting-started'));
check('docs: a page in a subdirectory resolves', true, is_string($docs->docFile('superpowers/plans/2026-09-30-menus-followups')));
foreach (['../CLAUDE', '../../../../etc/passwd', 'superpowers/../../CLAUDE', '/etc/passwd', '..', 'getting-started.md', "getting-started\0", 'missing-page', ''] as $page) {
    check('docs: ' . json_encode($page) . ' is not served', null, $docs->docFile($page));
}
try {
    $docs->actionRead('../CLAUDE');
    $result = 'served';
} catch (\Throwable $e) {
    $result = get_class($e);
}
check('docs: read of a traversal page is a 404', \yii\web\NotFoundHttpException::class, $result);
$link = $docsDir . '/access-test-link-' . getmypid() . '.md';
@symlink(dirname(__DIR__) . '/CLAUDE.md', $link);
check('docs: a symlink pointing outside is not served', null, $docs->docFile(basename($link, '.md')));
@unlink($link);

echo "\nAPI module\n";
const API_ADMIN = 'a0000000-0000-4000-8000-0000000000a9';
const STRONG_SECRET = 'a-long-random-jwt-secret-for-the-tests-0123456789';
const ADMIN_PASSWORD = 'correct horse battery staple';
define('ADMIN_PASSWORD_HASH', password_hash(ADMIN_PASSWORD, PASSWORD_BCRYPT, ['cost' => 4]));

/**
 * Fresh app with a user table, CrelishUser as identity class and the API module.
 */
function apiApp(mixed $role = null, array $server = [], array $appParams = []): \giantbits\crelish\modules\api\Module
{
    $app = accessApp($role, $server);
    $app->params = array_merge($app->params, $appParams);
    $app->user->identityClass = \giantbits\crelish\components\CrelishUser::class;
    $app->db->createCommand()->createTable('user', [
        'uuid' => 'varchar(36) NOT NULL PRIMARY KEY',
        'email' => 'varchar(255) NULL',
        'authKey' => 'varchar(255) NULL',
        'role' => 'integer NULL',
        'state' => 'integer NULL',
        'password' => 'varchar(255) NULL',
        'nameFirst' => 'varchar(255) NULL',
        'nameLast' => 'varchar(255) NULL',
    ])->execute();
    $app->db->createCommand()->insert('user', ['uuid' => API_ADMIN, 'email' => 'admin@example.test', 'authKey' => 'admin-auth-key-0123456789', 'role' => 9, 'state' => 2, 'password' => ADMIN_PASSWORD_HASH, 'nameFirst' => 'Ada', 'nameLast' => 'Admin'])->execute();
    $app->db->createCommand()->insert('user', ['uuid' => 'a0000000-0000-4000-8000-0000000000e0', 'email' => 'empty@example.test', 'authKey' => '', 'role' => 9, 'state' => 2])->execute();

    $module = new \giantbits\crelish\modules\api\Module('crelish-api', $app);
    $app->setModule('crelish-api', $module);

    return $module;
}

class AccessTestUserRecord extends \yii\db\ActiveRecord
{
    /** set by CrelishUser::crelishLogin() */
    public $initials;

    public static function tableName(): string
    {
        return 'user';
    }
}
class_alias(AccessTestUserRecord::class, 'app\\workspace\\models\\User');

/**
 * Run the API content controller's beforeAction with these query params.
 */
function apiGuard(\giantbits\crelish\modules\api\Module $module, string $actionId, array $query): bool|string
{
    Yii::$app->request->setQueryParams($query);

    try {
        $controller = new \giantbits\crelish\modules\api\controllers\ContentController('content', $module);
        $action = $controller->createAction($actionId);
        $controller->action = $action;
        return $controller->beforeAction($action);
    } catch (\Throwable $e) {
        return get_class($e);
    }
}

/**
 * An HS256 token signed by hand, as an attacker would: php-jwt 7 refuses to sign with a
 * short key, but a forged token does not need the library.
 */
function jwtFor(string $sub, string $key): string
{
    $b64 = static fn(string $s): string => rtrim(strtr(base64_encode($s), '+/', '-_'), '=');
    $head = $b64(json_encode(['typ' => 'JWT', 'alg' => 'HS256']));
    $body = $b64(json_encode(['iat' => time(), 'exp' => time() + 3600, 'sub' => $sub]));

    return "$head.$body." . $b64(hash_hmac('sha256', "$head.$body", $key, true));
}

$unauthorized = \yii\web\UnauthorizedHttpException::class;
$forbidden = \yii\web\ForbiddenHttpException::class;
check('api guest: index is unauthorized', $unauthorized, apiGuard(apiApp(), 'index', ['type' => 'page']));
check('api guest: view is unauthorized', $unauthorized, apiGuard(apiApp(), 'view', ['type' => 'page', 'id' => 'x']));
check('api guest: user list is unauthorized', $unauthorized, apiGuard(apiApp(), 'index', ['type' => 'user']));
check('api session admin: index passes', true, apiGuard(apiApp(9), 'index', ['type' => 'page']));
check('api session admin: user list passes', true, apiGuard(apiApp(9), 'index', ['type' => 'user']));
check('api session admin: create passes', true, apiGuard(apiApp(9), 'create', ['type' => 'page']));
check('api role 1: page list is forbidden', $forbidden, apiGuard(apiApp(1), 'index', ['type' => 'page']));
check('api role 1: page record is forbidden', $forbidden, apiGuard(apiApp(1), 'view', ['type' => 'page', 'id' => 'x']));
check('api role 1: "User" (other case) is forbidden', $forbidden, apiGuard(apiApp(1), 'index', ['type' => 'User']));
check('api session admin: "User" passes', true, apiGuard(apiApp(9), 'index', ['type' => 'User']));
check('api role 1: user list is forbidden', $forbidden, apiGuard(apiApp(1), 'index', ['type' => 'user']));
check('api role 1: user record is forbidden', $forbidden, apiGuard(apiApp(1), 'view', ['type' => 'user', 'id' => API_ADMIN]));
check('api role 1: create is forbidden', $forbidden, apiGuard(apiApp(1), 'create', ['type' => 'page']));
check('api role 1: delete is forbidden', $forbidden, apiGuard(apiApp(1), 'delete', ['type' => 'page', 'id' => 'x']));

echo "\nAPI tokens\n";
check('numeric access_token is no login', $unauthorized, apiGuard(apiApp(null, ['QUERY_STRING' => '']), 'index', ['type' => 'page', 'access_token' => '1']));
check('empty bearer token is no login', $unauthorized, apiGuard(apiApp(null, ['HTTP_AUTHORIZATION' => 'Bearer ']), 'index', ['type' => 'page']));
check('auth key as access_token still logs in', true, apiGuard(apiApp(), 'index', ['type' => 'page', 'access_token' => 'admin-auth-key-0123456789']));
apiApp();
check('findIdentity of an unknown user is null', null, \giantbits\crelish\components\CrelishUser::findIdentity('no-such-user'));
check('findIdentityByAccessToken of an empty token is null', null, \giantbits\crelish\components\CrelishUser::findIdentityByAccessToken(''));

use giantbits\crelish\modules\api\components\JwtSecret;

foreach (['missing' => [], 'the built-in default' => ['jwtSecretKey' => 'your-secret-key-here'], 'the config/params.php default' => ['jwtSecretKey' => 'your-secret-key-change-this-in-production'], 'a short secret' => ['jwtSecretKey' => 'short-secret'], 'a non-string' => ['jwtSecretKey' => 12345678901234567890123456789012345]] as $name => $appParams) {
    apiApp(null, [], $appParams);
    check("jwt secret $name: JWT is disabled", false, JwtSecret::isEnabled());
    check("jwt secret $name: no default is put into params", $appParams['jwtSecretKey'] ?? null, Yii::$app->params['jwtSecretKey'] ?? null);
}
$forgedDefault = jwtFor(API_ADMIN, 'your-secret-key-here');
check('jwt forged with the default key: bearer is unauthorized', $unauthorized, apiGuard(apiApp(null, ['HTTP_AUTHORIZATION' => 'Bearer ' . $forgedDefault]), 'index', ['type' => 'page']));
check('jwt forged with the default key: query param is unauthorized', $unauthorized, apiGuard(apiApp(), 'index', ['type' => 'page', 'access_token' => $forgedDefault]));
$short = jwtFor(API_ADMIN, str_repeat('k', 31));
check('jwt with a 31-char secret: bearer is unauthorized', $unauthorized, apiGuard(apiApp(null, ['HTTP_AUTHORIZATION' => 'Bearer ' . $short], ['jwtSecretKey' => str_repeat('k', 31)]), 'index', ['type' => 'page']));
apiApp(null, [], ['jwtSecretKey' => STRONG_SECRET]);
check('jwt with a strong secret is enabled', true, JwtSecret::isEnabled());
check('jwt with a strong secret: valid token logs in', true, apiGuard(apiApp(null, ['HTTP_AUTHORIZATION' => 'Bearer ' . jwtFor(API_ADMIN, STRONG_SECRET)], ['jwtSecretKey' => STRONG_SECRET]), 'index', ['type' => 'page']));
check('jwt with a strong secret: token signed with another key is unauthorized', $unauthorized, apiGuard(apiApp(null, ['HTTP_AUTHORIZATION' => 'Bearer ' . $forgedDefault], ['jwtSecretKey' => STRONG_SECRET]), 'index', ['type' => 'page']));
check('jwt with a strong secret: a token signed by the library logs in too', true, apiGuard(apiApp(null, ['HTTP_AUTHORIZATION' => 'Bearer ' . \Firebase\JWT\JWT::encode(['iat' => time(), 'exp' => time() + 3600, 'sub' => API_ADMIN], STRONG_SECRET, 'HS256')], ['jwtSecretKey' => STRONG_SECRET]), 'index', ['type' => 'page']));
check('jwt with a strong secret: unknown sub is unauthorized', $unauthorized, apiGuard(apiApp(null, ['HTTP_AUTHORIZATION' => 'Bearer ' . jwtFor('nobody', STRONG_SECRET)], ['jwtSecretKey' => STRONG_SECRET]), 'index', ['type' => 'page']));

echo "\nAdmin login form\n";
/**
 * crelishLogin() with this data on a fresh app; returns whether a user is logged in afterwards and who.
 */
function loginWith(array $data): array
{
    apiApp();
    $result = \giantbits\crelish\components\CrelishUser::crelishLogin($data);

    return [(bool)$result, Yii::$app->user->isGuest ? null : Yii::$app->user->id];
}

check('login: uuid alone does not log in', [false, null], loginWith(['uuid' => API_ADMIN]));
check('login: uuid with a wrong password does not log in', [false, null], loginWith(['uuid' => API_ADMIN, 'password' => 'wrong']));
check('login: uuid with email and a wrong password does not log in', [false, null], loginWith(['uuid' => API_ADMIN, 'email' => 'admin@example.test', 'password' => 'wrong']));
check('login: email with a wrong password does not log in', [false, null], loginWith(['email' => 'admin@example.test', 'password' => 'wrong']));
check('login: email and password log in', [true, API_ADMIN], loginWith(['email' => 'admin@example.test', 'password' => ADMIN_PASSWORD]));
check('login: a uuid of another user next to correct credentials is ignored', [true, API_ADMIN], loginWith(['uuid' => 'a0000000-0000-4000-8000-0000000000e0', 'email' => 'admin@example.test', 'password' => ADMIN_PASSWORD]));
check('login: missing fields do not log in', [false, null], loginWith([]));
check('login: array values do not log in', [false, null], loginWith(['email' => ['admin@example.test'], 'password' => [ADMIN_PASSWORD]]));
apiApp();
check('login: null data does not log in', false, (bool)\giantbits\crelish\components\CrelishUser::crelishLogin(null));
check('login: then the admin passes the guard', true, (function (): bool {
    apiApp();
    \giantbits\crelish\components\CrelishUser::crelishLogin(['email' => 'admin@example.test', 'password' => ADMIN_PASSWORD]);
    return CrelishAccess::isAdmin();
})());

echo "\nDisabled accounts\n";
const DISABLED_USER = 'a0000000-0000-4000-8000-0000000000d0';

/**
 * API app with an extra admin account in the given state.
 */
function disabledApp(mixed $state, array $server = [], array $appParams = []): \giantbits\crelish\modules\api\Module
{
    $module = apiApp(null, $server, $appParams);
    Yii::$app->db->createCommand()->insert('user', [
        'uuid' => DISABLED_USER, 'email' => 'disabled@example.test', 'authKey' => 'disabled-auth-key-0123456789',
        'role' => 9, 'state' => $state, 'password' => ADMIN_PASSWORD_HASH,
    ])->execute();

    return $module;
}

/**
 * API auth/login with these credentials; returns the response code.
 */
function apiLogin(\giantbits\crelish\modules\api\Module $module, string $username, string $password): int
{
    Yii::$app->request->setBodyParams(['username' => $username, 'password' => $password]);
    $result = (new \giantbits\crelish\modules\api\controllers\AuthController('auth', $module))->actionLogin();

    return $result['code'];
}

use giantbits\crelish\components\CrelishUser;

foreach ([0 => 'offline', 1 => 'draft/pending', 3 => 'archived'] as $state => $name) {
    $module = disabledApp($state);
    check("state $state ($name): findIdentity is null", null, CrelishUser::findIdentity(DISABLED_USER));
    check("state $state ($name): findIdentityByAccessToken is null", null, CrelishUser::findIdentityByAccessToken('disabled-auth-key-0123456789'));
    check("state $state ($name): API login is refused", 401, apiLogin($module, 'disabled@example.test', ADMIN_PASSWORD));
    check("state $state ($name): login form is refused", false, (bool)CrelishUser::crelishLogin(['email' => 'disabled@example.test', 'password' => ADMIN_PASSWORD]));
    check("state $state ($name): access_token is unauthorized", $unauthorized, apiGuard(disabledApp($state), 'index', ['type' => 'page', 'access_token' => 'disabled-auth-key-0123456789']));
    check("state $state ($name): JWT is unauthorized", $unauthorized, apiGuard(disabledApp($state, ['HTTP_AUTHORIZATION' => 'Bearer ' . jwtFor(DISABLED_USER, STRONG_SECRET)], ['jwtSecretKey' => STRONG_SECRET]), 'index', ['type' => 'page']));
}
$module = disabledApp(2);
check('state 2: findIdentity works', DISABLED_USER, CrelishUser::findIdentity(DISABLED_USER)?->getId());
check('state 2: findIdentityByAccessToken works', DISABLED_USER, CrelishUser::findIdentityByAccessToken('disabled-auth-key-0123456789')?->getId());
check('state 2: API login works', 200, apiLogin($module, 'disabled@example.test', ADMIN_PASSWORD));
check('API login with a wrong password is refused', 401, apiLogin(apiApp(), 'admin@example.test', 'wrong'));
check('state "2" (string) is active', DISABLED_USER, (function () {
    disabledApp('2');
    return CrelishUser::findIdentity(DISABLED_USER)?->getId();
})());

echo "\nAPI auth controller\n";
$module = apiApp(null, ['HTTP_AUTHORIZATION' => 'Bearer not.a.jwt'], ['jwtSecretKey' => STRONG_SECRET]);
$auth = new \giantbits\crelish\modules\api\controllers\AuthController('auth', $module);
check('auth/debug is gone', true, $auth->createAction('debug') === null);
check('AuthDebug is gone', false, class_exists(\giantbits\crelish\modules\api\components\AuthDebug::class));
check('no verb rule for the missing refresh action', false, array_key_exists('refresh', $auth->behaviors()['verbs']['actions']));
$result = $auth->actionValidateToken();
check('validate-token: garbage gets 401', 401, $result['code']);
check('validate-token: generic message, no exception text', 'Invalid token', $result['message']);
$module = apiApp(null, ['HTTP_AUTHORIZATION' => 'Bearer ' . jwtFor(API_ADMIN, STRONG_SECRET)]);
$result = (new \giantbits\crelish\modules\api\controllers\AuthController('auth', $module))->actionValidateToken();
check('validate-token: JWT disabled gets the generic message', ['code' => 401, 'message' => 'Invalid token'], ['code' => $result['code'], 'message' => $result['message']]);

echo "\nNo tokens in the log\n";
/**
 * Logger that keeps every message
 */
class AccessTestLogger extends \yii\log\Logger
{
    public array $all = [];

    public function log($message, $level, $category = 'application')
    {
        // Yii's own SQL traces/profiling show bound values (e.g. the authKey lookup); framework debug output
        if (str_starts_with((string)$category, 'yii\\db\\')) {
            return;
        }
        $this->all[] = is_string($message) ? $message : json_encode($message);
    }
}

/**
 * Messages logged while the API authenticates this request.
 */
function loggedDuring(array $server, array $query, array $appParams = ['jwtSecretKey' => STRONG_SECRET]): string
{
    $module = apiApp(null, $server + ['HTTP_COOKIE' => 'PHPSESSID=sessioncookievalue123456'], $appParams);
    $logger = new AccessTestLogger();
    Yii::setLogger($logger);
    apiGuard($module, 'index', $query);
    Yii::setLogger(null);

    return implode("\n", $logger->all);
}

$secretJwt = \Firebase\JWT\JWT::encode(['iat' => time(), 'exp' => time() + 3600, 'sub' => API_ADMIN, 'access_token' => 'payloadtokenSECRET42'], STRONG_SECRET, 'HS256');
$logs = [
    'bearer JWT' => loggedDuring(['HTTP_AUTHORIZATION' => 'Bearer ' . $secretJwt], ['type' => 'page']),
    'bearer auth key' => loggedDuring(['HTTP_AUTHORIZATION' => 'Bearer admin-auth-key-0123456789'], ['type' => 'page']),
    'bearer unknown token' => loggedDuring(['HTTP_AUTHORIZATION' => 'Bearer unknownTOKENsecret99'], ['type' => 'page']),
    'query auth key' => loggedDuring([], ['type' => 'page', 'access_token' => 'admin-auth-key-0123456789']),
    'query JWT' => loggedDuring([], ['type' => 'page', 'access_token' => $secretJwt]),
];
foreach ($logs as $name => $log) {
    check("log ($name): no JWT", false, str_contains($log, substr($secretJwt, 0, 12)) || str_contains($log, substr($secretJwt, 37, 12)));
    check("log ($name): no JWT payload access_token", false, str_contains($log, 'payloadtoken'));
    check("log ($name): no auth key", false, str_contains($log, 'admin-auth'));
    check("log ($name): no unknown token", false, str_contains($log, 'unknownTOK'));
    check("log ($name): no session cookie value", false, str_contains($log, 'sessioncook'));
}
check('log: something was logged at all (sanity)', true, $logs['bearer JWT'] !== '');

echo "\nDefault admin bootstrap\n";
/**
 * UserController::ensureBootstrapAdmin() with injected user count and creator.
 *
 * @return array{0: ?string, 1: bool} setup message, whether the default admin was created
 */
function bootstrapAdmin(bool $devEnv, int $users): array
{
    accessApp();
    $created = false;
    $controller = new \giantbits\crelish\controllers\UserController('user', Yii::$app);
    $message = $controller->ensureBootstrapAdmin($devEnv, static fn() => $users, static function () use (&$created): void {
        $created = true;
    });

    return [$message, $created];
}

[$message, $created] = bootstrapAdmin(false, 0);
check('no users, not dev: no default admin is created', false, $created);
check('no users, not dev: the login page says how to create an admin', true, is_string($message) && str_contains($message, 'crelish/admin/create-default-admin'));
check('no users, dev: the default admin is created (as before)', [null, true], bootstrapAdmin(true, 0));
check('users exist, not dev: nothing happens', [null, false], bootstrapAdmin(false, 3));
check('users exist, dev: nothing happens', [null, false], bootstrapAdmin(true, 3));
check('test environment is not dev', false, YII_ENV_DEV);

echo "\nEditor roles below admin (params crelish.access)\n";
// 5 = editor, 7 = core team; controllers not listed stay admin only.
const EDITOR_ACCESS = ['access' => [
    'minRole' => 5,
    'routes' => ['dashboard' => 5, 'page' => 5, 'content' => 5, 'content-target' => 5, 'translation' => 7, 'translation/translate' => 5, 'user' => 7, 'exhibitor-contingent' => 7],
    'ctypes' => ['user' => 7, 'registration' => 7],
]];
/** Run the guard with query parameters, as editorApp(role) set them. */
function editorGuard(mixed $role, array $target, array $query = [], array $server = []): array
{
    accessApp($role, $server, EDITOR_ACCESS);
    Yii::$app->request->setQueryParams($query);
    return runGuard(...$target);
}
$page = [\giantbits\crelish\controllers\PageController::class, 'page', 'update'];
$translation = [\giantbits\crelish\controllers\TranslationController::class, 'translation', 'save'];
$settings = [\giantbits\crelish\controllers\SettingsController::class, 'settings', 'index'];
$content = [\giantbits\crelish\controllers\ContentController::class, 'content', 'index'];

accessApp(8);
[$result] = runGuard(...$page);
check('without the setting role 8 is still stopped', false, $result);
check('without the setting the editor minimum is the admin role', 9, CrelishAccess::minRole());

[$result, $status] = editorGuard(5, $page);
check('editor: a listed editor page runs', true, $result);
check('editor: not redirected', 200, $status);
[$result, $status, $location] = editorGuard(5, $translation);
check('editor: a core-team page does not run', false, $result);
check('editor: sent back to the dashboard', true, $status === 302 && str_contains((string)$location, 'dashboard'));
[$result, $status] = editorGuard(5, $translation, [], ['HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest']);
check('editor, ajax: a core-team page is a 403', 403, $status);
[$result] = editorGuard(7, $translation);
check('core team: a core-team page runs', true, $result);
[$result, $status, $location] = editorGuard(7, $settings);
check('core team: an unlisted page (settings) does not run', false, $result);
check('core team: sent back to the dashboard', true, str_contains((string)$location, 'dashboard'));
[$result] = editorGuard(9, $settings);
check('admin: an unlisted page runs', true, $result);
[$result, $status, $location] = editorGuard(4, $page);
check('below the editor minimum: stopped', false, $result);
check('below the editor minimum: sent home, not to the dashboard', true, $status === 302 && !str_contains((string)$location, 'dashboard'));

[$result] = editorGuard(5, $content, ['ctype' => 'event']);
check('editor: an ordinary content type runs', true, $result);
[$result] = editorGuard(5, $content, ['ctype' => 'user']);
check('editor: the user content type does not run', false, $result);
[$result] = editorGuard(5, $content, ['ctype' => 'Registration']);
check('editor: a restricted content type matches case-insensitively', false, $result);
[$result] = editorGuard(7, $content, ['ctype' => 'user']);
check('core team: the user content type runs', true, $result);
// Crelish keeps the last ctype in the session and puts it back into $_GET on every admin page:
// on the dashboard or the pages it means nothing and must not lock an editor out.
[$result] = editorGuard(5, [\giantbits\crelish\controllers\DashboardController::class, 'dashboard', 'index'], ['ctype' => 'user']);
check('editor: a remembered ctype does not lock the dashboard', true, $result);
[$result] = editorGuard(5, $page, ['ctype' => 'user']);
check('editor: nor the pages', true, $result);
[$result] = editorGuard(5, [\giantbits\crelish\controllers\ContentController::class, 'content', 'update'], ['ctype' => 'user']);
check('editor: on the content form it still counts', false, $result);
[$result] = editorGuard(7, [\giantbits\crelish\controllers\UserController::class, 'user', 'password-link']);
check('editor: Kernteam reaches the invitation link endpoint', true, $result);
[$result] = editorGuard(5, [\giantbits\crelish\controllers\UserController::class, 'user', 'password-link']);
check('editor: Redaktion does not', false, $result);
accessApp(5, [], EDITOR_ACCESS);
Yii::$app->session->set('ctype', 'user');
Yii::$app->request->setQueryParams(['ctype' => 'user']);
runGuard(\giantbits\crelish\controllers\ContentController::class, 'content', 'index');
check('editor: a refused content type is forgotten, so "Inhalte" opens again', null, Yii::$app->session->get('ctype'));

// The relation selects in the content forms read /crelish-api/content/<ctype>: whoever may open
// a content type in "Inhalte" may read it there too. Writes and user records stay admin only.
function editorApi(mixed $role, bool $withAccess = true): \giantbits\crelish\modules\api\Module
{
    $module = apiApp($role);
    if ($withAccess) {
        Yii::$app->params['crelish']['access'] = EDITOR_ACCESS['access'];
    }
    return $module;
}
check('api editor: event list passes', true, apiGuard(editorApi(5), 'index', ['type' => 'event']));
check('api editor: event record passes', true, apiGuard(editorApi(5), 'view', ['type' => 'event', 'id' => 'x']));
check('api editor: a core-team content type is forbidden', $forbidden, apiGuard(editorApi(5), 'index', ['type' => 'Registration']));
check('api core team: that content type passes', true, apiGuard(editorApi(7), 'index', ['type' => 'registration']));
check('api core team: user list stays admin only', $forbidden, apiGuard(editorApi(7), 'index', ['type' => 'user']));
check('api core team: user record stays admin only', $forbidden, apiGuard(editorApi(7), 'view', ['type' => 'User', 'id' => API_ADMIN]));
check('api editor: create is forbidden', $forbidden, apiGuard(editorApi(5), 'create', ['type' => 'event']));
check('api editor: update is forbidden', $forbidden, apiGuard(editorApi(5), 'update', ['type' => 'event', 'id' => 'x']));
check('api core team: delete is forbidden', $forbidden, apiGuard(editorApi(7), 'delete', ['type' => 'event', 'id' => 'x']));
check('api below the editor minimum: event list is forbidden', $forbidden, apiGuard(editorApi(4), 'index', ['type' => 'event']));
check('api role 5 without the access setting: forbidden', $forbidden, apiGuard(editorApi(5, false), 'index', ['type' => 'event']));

accessApp(7, [], EDITOR_ACCESS);
check('camelCase controller ids match their kebab-case rule', true, CrelishAccess::canAccess('exhibitorContingent/index'));
check('kebab-case ids too', true, CrelishAccess::canAccess('exhibitor-contingent/index'));
check('core team can use the admin', true, CrelishAccess::canUseAdmin());
check('core team is not an admin', false, CrelishAccess::isAdmin());
accessApp(5, [], EDITOR_ACCESS);
check('editor: camelCase core-team controller is closed', false, CrelishAccess::canAccess('exhibitorContingent/index'));
check('editor: a single action can be opened (the form auto-translate)', true, CrelishAccess::canAccess('translation/translate'));
check('editor: the rest of that controller stays closed', false, CrelishAccess::canAccess('translation/index'));

$target = [\giantbits\crelish\controllers\ContentTargetController::class, 'content-target', 'search'];
[$result] = editorGuard(5, $target);
check('editor: a listed controller outside CrelishBaseController runs', true, $result);
accessApp(5);
[$result] = runGuard(...$target);
check('editor without the setting: still forbidden there', \yii\web\ForbiddenHttpException::class, strtok((string)$result, ':'));

accessApp(5, [], EDITOR_ACCESS);
$items = [['id' => 'page', 'url' => 'crelish/page/index'], ['id' => 'translation', 'url' => 'crelish/translation/index'],
    ['id' => 'settings', 'url' => 'crelish/settings/index'], ['id' => 'contingents', 'url' => 'crelish/exhibitorContingent/index']];
$sidebar = new \giantbits\crelish\components\CrelishSidebarManager();
check('editor: the sidebar only shows what the editor may open', ['page'], array_column(array_values($sidebar->filterItems($items)), 'id'));
accessApp(7, [], EDITOR_ACCESS);
check('core team: the sidebar hides admin-only items', ['page', 'translation', 'contingents'], array_column(array_values($sidebar->filterItems($items)), 'id'));
accessApp(9, [], EDITOR_ACCESS);
check('admin: the sidebar shows everything', 4, count($sidebar->filterItems($items)));

echo "\nCore team may manage users, but none above their own role\n";
accessApp(7, [], EDITOR_ACCESS);
check('core team may give role 7', true, CrelishAccess::mayManageUser(7));
check('core team may give role 5', true, CrelishAccess::mayManageUser(5));
check('core team may not give role 9', false, CrelishAccess::mayManageUser(9));
check('core team may not edit an admin', false, CrelishAccess::mayManageUser('9'));
accessApp(9, [], EDITOR_ACCESS);
check('admin may give role 9', true, CrelishAccess::mayManageUser(9));
/** Guard with a user table holding one admin and one editor. */
function userRecordGuard(mixed $role, array $target, array $query): array
{
    accessApp($role, [], EDITOR_ACCESS);
    Yii::$app->db->createCommand()->createTable('user', ['uuid' => 'varchar(36) PRIMARY KEY', 'role' => 'integer NULL'])->execute();
    Yii::$app->db->createCommand()->batchInsert('user', ['uuid', 'role'], [['admin-uuid', 9], ['editor-uuid', 5]])->execute();
    Yii::$app->request->setQueryParams($query);
    return runGuard(...$target);
}
$userUpdate = [\giantbits\crelish\controllers\UserController::class, 'user', 'update'];
$userDelete = [\giantbits\crelish\controllers\UserController::class, 'user', 'delete'];
$contentUpdate = [\giantbits\crelish\controllers\ContentController::class, 'content', 'update'];
[$result] = userRecordGuard(7, $userUpdate, ['uuid' => 'editor-uuid']);
check('core team: opens an editor account', true, $result);
[$result] = userRecordGuard(7, $userUpdate, ['uuid' => 'admin-uuid']);
check('core team: does not open an admin account', false, $result);
[$result] = userRecordGuard(7, $userDelete, ['uuid' => 'admin-uuid']);
check('core team: does not delete an admin account', false, $result);
[$result] = userRecordGuard(7, $contentUpdate, ['ctype' => 'user', 'uuid' => 'admin-uuid']);
check('core team: not through the content form either', false, $result);
[$result] = userRecordGuard(9, $userUpdate, ['uuid' => 'admin-uuid']);
check('admin: opens an admin account', true, $result);

echo "\nEvery admin controller is guarded\n";
foreach (glob(dirname(__DIR__) . '/controllers/*Controller.php') as $file) {
    $class = 'giantbits\\crelish\\controllers\\' . basename($file, '.php');
    if (!class_exists($class) || !is_subclass_of($class, CrelishBaseController::class)) {
        continue;
    }
    $id = \yii\helpers\Inflector::camel2id(substr(basename($file, '.php'), 0, -strlen('Controller')));
    $actions = [];
    foreach ((new ReflectionClass($class))->getMethods(ReflectionMethod::IS_PUBLIC) as $method) {
        if (preg_match('/^action([A-Z]\w*)$/', $method->name, $m) && $method->name !== 'actionError') {
            $actions[] = \yii\helpers\Inflector::camel2id($m[1]);
        }
    }
    foreach ($actions as $actionId) {
        if (CrelishAccess::isPublicRoute("$id/$actionId")) {
            continue;
        }
        accessApp();
        [$result] = runGuard($class, $id, $actionId);
        check("guest: $id/$actionId does not run", false, $result);
    }
}

shortLinkDone();
