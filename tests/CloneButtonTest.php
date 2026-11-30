<?php

/**
 * Clone button: deep-clone elements open the dialog, all others keep the prefill form.
 * Also the dialog controller: access, form, run, flash messages.
 *
 * Run with:  php tests/CloneButtonTest.php
 */

declare(strict_types=1);

namespace {
    require __DIR__ . '/shortlink/bootstrap.php';
}

namespace app\workspace\models {
    final class Edition extends \yii\db\ActiveRecord
    {
        public static function tableName(): string
        {
            return 'edition';
        }
    }

    final class Editionlink extends \yii\db\ActiveRecord
    {
        public static function tableName(): string
        {
            return 'editionlink';
        }
    }

    final class Editionnote extends \yii\db\ActiveRecord
    {
        public static function tableName(): string
        {
            return 'editionnote';
        }
    }
}

namespace {
    use giantbits\crelish\components\DeepClone\DeepCloneResult;
    use giantbits\crelish\components\widgets\HeaderBar;
    use giantbits\crelish\controllers\CloneController;
    use yii\db\Query;
    use yii\web\NotFoundHttpException;

    final class CloneButtonHooks
    {
        public static function defaults(array $sourceRow): array
        {
            return ['year' => $sourceRow['year'] + 1];
        }

        public static function hook(array $source, array $copy, array $input, DeepCloneResult $result): void
        {
            if (($input['year'] ?? '') === 'boom') {
                throw new RuntimeException('hook failed <img src=x onerror=alert(1)>');
            }
            if (($input['year'] ?? '') === 'dbboom') {
                throw new \yii\db\Exception('SQLSTATE[23000]: secret table detail');
            }
            $result->messages[] = 'Hook lief mit ' . ($input['year'] ?? '-');
        }
    }

    class CloneButtonIdentity implements \yii\web\IdentityInterface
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

    /**
     * Records flashes in memory (the shared stub has no flash storage)
     */
    class CloneButtonSession extends ShortLinkTestSession
    {
        public array $flashes = [];

        public function setFlash($key, $value = true, $removeAfterAccess = true): void
        {
            $this->flashes[$key] = $value;
        }

        public function getAllFlashes($delete = false): array
        {
            return $this->flashes;
        }
    }

    shortLinkApp();

    echo "cloneUrl\n";
    $deep = json_decode('{"clone":{"deep":true}}');
    $plain = json_decode('{"key":"page"}');
    $off = json_decode('{"clone":{"deep":false}}');
    $url = HeaderBar::cloneUrl('crelish', 'content', 'event', 'U-1', $deep);
    check('deep: dialog url', '/crelish/clone/form?ctype=event&uuid=U-1', $url);
    check('no clone block: prefill url as before', '/crelish/content/create?ctype=event&prefill=U-1', HeaderBar::cloneUrl('crelish', 'content', 'event', 'U-1', $plain));
    check('no definition: prefill url', '/crelish/content/create?ctype=event&prefill=U-1', HeaderBar::cloneUrl('crelish', 'content', 'event', 'U-1', null));
    check('deep false: prefill url', '/crelish/content/create?ctype=event&prefill=U-1', HeaderBar::cloneUrl('crelish', 'content', 'event', 'U-1', $off));
    check('other module/controller kept in prefill url', '/admin/page/create?ctype=page&prefill=X', HeaderBar::cloneUrl('admin', 'page', 'page', 'X', null));

    // Controller with a temp workspace
    $root = sys_get_temp_dir() . '/crelish-clone-test-' . getmypid();
    foreach (['/workspace/elements', '/web/assets', '/runtime'] as $dir) {
        @mkdir($root . $dir, 0777, true);
    }
    register_shutdown_function(static fn() => \yii\helpers\FileHelper::removeDirectory($root));
    file_put_contents("$root/workspace/elements/edition.json", json_encode([
        'key' => 'edition', 'storage' => 'db',
        'fields' => [['key' => 'name', 'label' => 'Name', 'type' => 'textInput'], ['key' => 'year', 'label' => 'Jahr', 'type' => 'textInput']],
        'clone' => [
            'deep' => true,
            'children' => [['ctype' => 'editionlink', 'foreignKey' => 'edition'], ['ctype' => 'editionnote', 'foreignKey' => 'edition']],
            'junctions' => [['table' => 'edition_person', 'foreignKey' => 'edition', 'label' => 'Ansprechpersonen']],
            'inputs' => [['key' => 'year', 'label' => 'Jahr der Kopie', 'type' => 'date']],
            'defaults' => 'CloneButtonHooks::defaults',
            'hook' => 'CloneButtonHooks::hook',
        ],
    ]));
    file_put_contents("$root/workspace/elements/editionlink.json", json_encode(['key' => 'editionlink', 'storage' => 'db', 'label' => 'Sponsoren', 'labelSingular' => 'Sponsor', 'fields' => []]));
    // No labels: the element key is the last resort
    file_put_contents("$root/workspace/elements/editionnote.json", json_encode(['key' => 'editionnote', 'storage' => 'db', 'fields' => []]));
    file_put_contents("$root/workspace/elements/plain.json", json_encode(['key' => 'plain', 'storage' => 'db', 'fields' => [['key' => 'name', 'label' => 'Name', 'type' => 'textInput']]]));

    function cloneApp(mixed $role = 9, string $method = 'GET'): \yii\web\Application
    {
        global $root;
        $_POST = [];
        $app = shortLinkApp([], ['REQUEST_METHOD' => $method], [
            'basePath' => $root,
            'vendorPath' => dirname(__DIR__) . '/vendor',
            'aliases' => ['@bower' => dirname(__DIR__) . '/vendor/bower-asset', '@npm' => dirname(__DIR__) . '/vendor/npm-asset'],
            'components' => [
                'session' => ['class' => CloneButtonSession::class],
                'assetManager' => ['basePath' => $root . '/web/assets', 'baseUrl' => '/assets'],
                'view' => ['renderers' => ['twig' => array_merge(\giantbits\crelish\config\ComponentsConfig::getConfig()['view']['renderers']['twig'], ['cachePath' => false])]],
            ],
        ]);
        Yii::setAlias('@app', $root);
        Yii::setAlias('@webroot', $root . '/web');
        Yii::setAlias('@web', '');
        Yii::setAlias('@workspace', $root . '/workspace');
        if ($role !== null) {
            $app->user->setIdentity(new CloneButtonIdentity($role));
        }
        $db = $app->db;
        $db->createCommand('CREATE TABLE edition (uuid varchar(36) PRIMARY KEY, name varchar(100), year integer, state integer, created integer, updated integer)')->execute();
        $db->createCommand('CREATE TABLE plain (uuid varchar(36) PRIMARY KEY, name varchar(100), state integer)')->execute();
        $db->createCommand('CREATE TABLE editionlink (uuid varchar(36) PRIMARY KEY, edition varchar(36), state integer)')->execute();
        $db->createCommand('CREATE TABLE editionnote (uuid varchar(36) PRIMARY KEY, edition varchar(36), state integer)')->execute();
        $db->createCommand('CREATE TABLE edition_person (id integer primary key autoincrement, edition varchar(36), person varchar(36))')->execute();
        foreach (['L1', 'L2'] as $link) {
            $db->createCommand()->insert('editionlink', ['uuid' => $link, 'edition' => 'E1', 'state' => 2])->execute();
        }
        $db->createCommand()->insert('editionnote', ['uuid' => 'N1', 'edition' => 'E1', 'state' => 2])->execute();
        $db->createCommand()->insert('edition_person', ['edition' => 'E1', 'person' => 'P1'])->execute();
        $db->createCommand()->insert('edition', ['uuid' => 'E1', 'name' => 'IHF 2026', 'year' => 2026, 'state' => 2, 'created' => 1, 'updated' => 1])->execute();
        $db->createCommand()->insert('plain', ['uuid' => 'P1', 'name' => 'Plain', 'state' => 2])->execute();

        return $app;
    }

    function cloneRun(string $action, array $query, array $body = [], bool $csrf = false): mixed
    {
        $request = Yii::$app->request;
        $request->enableCsrfValidation = $csrf;
        $request->setQueryParams($query);
        if ($request->getIsPost()) {
            $request->setBodyParams($body);
        }
        try {
            $controller = new CloneController('clone', new \yii\base\Module('crelish', Yii::$app));
            $controller->layout = false;
            $controller->setViewPath(dirname(__DIR__) . '/views/clone');

            return $controller->runAction($action, $query);
        } catch (\Throwable $e) {
            return $e;
        }
    }

    $editions = static fn(): int => (int)(new Query())->from('edition')->count('*', Yii::$app->db);
    $q = ['ctype' => 'edition', 'uuid' => 'E1'];

    echo "\nAccess and verbs\n";
    cloneApp(null);
    check('guest: form does not render', false, is_string(cloneRun('form', $q)));
    cloneApp(2);
    check('non-admin: form does not render', false, is_string(cloneRun('form', $q)));
    cloneApp(9, 'GET');
    check('run by GET is refused', \yii\web\MethodNotAllowedHttpException::class, ($r = cloneRun('run', $q)) instanceof \Throwable ? get_class($r) : $r);
    cloneApp(9, 'POST');
    check('run without CSRF token is refused', \yii\web\BadRequestHttpException::class, ($r = cloneRun('run', $q, ['input' => ['year' => '2027']], true)) instanceof \Throwable ? get_class($r) : $r);
    check('nothing written', 1, $editions());

    echo "\nForm\n";
    cloneApp(9, 'GET');
    $html = cloneRun('form', $q);
    check('form renders', true, is_string($html));
    $html = is_string($html) ? $html : (string)$html->getMessage();
    check('form: source title', true, str_contains($html, 'IHF 2026'));
    check('form: input label', true, str_contains($html, 'Jahr der Kopie'));
    check('form: date input', true, str_contains($html, 'type="date"') && str_contains($html, 'name="input[year]"'));
    check('form: default from provider', true, str_contains($html, 'value="2027"'));
    check('form: submit label names the draft', true, str_contains($html, 'Kopie erstellen (Entwurf)'));
    check('form: no "offline" wording', false, str_contains($html, '(offline)'));
    check('form: csrf token', true, str_contains($html, Yii::$app->request->csrfParam));
    check('form: posts to run', true, str_contains($html, '/crelish/clone/run'));
    check('unknown record: 404', NotFoundHttpException::class, ($r = cloneRun('form', ['ctype' => 'edition', 'uuid' => 'nope'])) instanceof \Throwable ? get_class($r) : $r);
    check('element without clone: 404', NotFoundHttpException::class, ($r = cloneRun('form', ['ctype' => 'plain', 'uuid' => 'P1'])) instanceof \Throwable ? get_class($r) : $r);
    check('unknown element: 404', NotFoundHttpException::class, ($r = cloneRun('form', ['ctype' => 'nosuch', 'uuid' => 'x'])) instanceof \Throwable ? get_class($r) : $r);
    check('path in ctype: 404', NotFoundHttpException::class, ($r = cloneRun('form', ['ctype' => '../elements/edition', 'uuid' => 'E1'])) instanceof \Throwable ? get_class($r) : $r);

    echo "\nRun\n";
    cloneApp(9, 'POST');
    $response = cloneRun('run', $q, ['input' => ['year' => '2027', 'evil' => 'x']]);
    check('success: redirect response', true, $response instanceof \yii\web\Response);
    $location = $response instanceof \yii\web\Response ? (string)$response->headers->get('Location') : '';
    $new = (new Query())->from('edition')->where(['<>', 'uuid', 'E1'])->one(Yii::$app->db);
    check('success: copy is offline', 1, (int)($new['state'] ?? -1));
    check('success: redirect to update of the copy', true, $new && str_contains($location, '/crelish/content/update') && str_contains($location, 'ctype=edition') && str_contains($location, 'uuid=' . $new['uuid']));
    $flashes = Yii::$app->session->getAllFlashes();
    check('success: flash names the copied records by their labels', 'Kopie erstellt (Entwurf): Sponsoren 2, editionnote 1, Ansprechpersonen 1', is_array($flashes['success'] ?? null) ? ($flashes['success'][0] ?? null) : ($flashes['success'] ?? null));
    check('success: hook message as own flash line', true, in_array('Hook lief mit 2027', (array)($flashes['success'] ?? []), true));

    cloneApp(9, 'POST');
    $response = cloneRun('run', $q, ['input' => ['year' => 'boom']]);
    $location = $response instanceof \yii\web\Response ? (string)$response->headers->get('Location') : '';
    check('failure: back to the form', true, str_contains($location, '/crelish/clone/form') && str_contains($location, 'uuid=E1'));
    $flashes = Yii::$app->session->getAllFlashes();
    check('failure: error flash with the message, escaped', ['hook failed &lt;img src=x onerror=alert(1)&gt;'], (array)($flashes['error'] ?? []));
    check('failure: nothing written', 1, $editions());

    cloneApp(9, 'POST');
    cloneRun('run', $q, ['input' => ['year' => 'dbboom']]);
    $flashes = Yii::$app->session->getAllFlashes();
    check('database failure: a plain message, no SQL', ['Die Kopie konnte nicht erstellt werden (Datenbankfehler).'], (array)($flashes['error'] ?? []));

    echo "\nFlash display\n";
    check('a single flash fades as before', 2500, \giantbits\crelish\widgets\FlashMessages::delayFor(['success' => 'Gespeichert']));
    check('a flash given as a list (the clone result) stays until closed', 0, \giantbits\crelish\widgets\FlashMessages::delayFor(['success' => ['Kopie erstellt', 'Hinweis']]));
    check('no flashes', 2500, \giantbits\crelish\widgets\FlashMessages::delayFor([]));

    cloneApp(9, 'POST');
    check('run on unknown record: 404', NotFoundHttpException::class, ($r = cloneRun('run', ['ctype' => 'edition', 'uuid' => 'nope'], ['input' => []])) instanceof \Throwable ? get_class($r) : $r);

    shortLinkDone();
}
