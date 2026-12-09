<?php

/**
 * linkedRecords field: config resolution from the parent element, access
 * control, the endpoints (including uuids of another parent, which must be
 * refused with nothing written) and the panel markup.
 *
 * Run with:  php tests/LinkedRecordsEndpointTest.php
 */

declare(strict_types=1);

namespace {
    require __DIR__ . '/shortlink/bootstrap.php';
}

namespace app\workspace\models {

    /**
     * Resolved by CrelishModelResolver's legacy ucfirst() fallback; only tableName() is used.
     */
    final class Fixture extends \yii\db\ActiveRecord
    {
        public static function tableName(): string
        {
            return 'fixture';
        }
    }

    final class Fixturechild extends \yii\db\ActiveRecord
    {
        public static function tableName(): string
        {
            return 'fixturechild';
        }
    }

    final class Fixturenote extends \yii\db\ActiveRecord
    {
        public static function tableName(): string
        {
            return 'fixturenote';
        }
    }

    final class Fixturepicked extends \yii\db\ActiveRecord
    {
        public static function tableName(): string
        {
            return 'fixturepicked';
        }
    }
}

namespace {

    use giantbits\crelish\components\LinkedRecords\LinkedRecordsConfig;
    use giantbits\crelish\config\ComponentsConfig;
    use giantbits\crelish\controllers\LinkedRecordsController;
    use giantbits\crelish\plugins\linkedrecords\LinkedRecords;
    use yii\db\Query;
    use yii\web\BadRequestHttpException;
    use yii\web\ForbiddenHttpException;

    /** defaultsFrom target of the "contacts" fixture field. */
    final class DefaultsFixture
    {
        public static array $picks = [];
        public static int $calls = 0;

        public static function picks(string $parent): array
        {
            self::$calls++;

            return self::$picks;
        }
    }

    /**
     * Logged-in user stub with a role
     */
    class LinkedRecordsTestIdentity implements \yii\web\IdentityInterface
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

    const PARENT_A = 'p0000000-0000-4000-8000-00000000000a';
    const PARENT_B = 'p0000000-0000-4000-8000-00000000000b';

    $root = sys_get_temp_dir() . '/crelish-linked-records-test-' . getmypid();
    foreach (['/workspace/elements', '/web/assets', '/runtime'] as $dir) {
        @mkdir($root . $dir, 0777, true);
    }
    register_shutdown_function(static function () use ($root): void {
        \yii\helpers\FileHelper::removeDirectory($root);
    });

    $sponsorsField = [
        'key' => 'sponsors', 'label' => 'Sponsoren', 'type' => 'linkedRecords', 'virtual' => true,
        'config' => [
            'ctype' => 'fixturechild', 'foreignKey' => 'event', 'pick' => 'sponsor', 'section' => 'level',
            'subsection' => 'groupLabel', 'sort' => 'sortOrder', 'collapseOver' => 2, 'addLabel' => '+ Sponsor',
            'alphaSort' => ['partner'],
        ],
    ];
    $elements = [
        'fixture' => ['key' => 'fixture', 'storage' => 'db', 'fields' => [
            ['key' => 'title', 'label' => 'Titel', 'type' => 'textInput'],
            $sponsorsField,
            ['key' => 'notes', 'label' => 'Notizen', 'type' => 'linkedRecords', 'virtual' => true, 'config' => ['ctype' => 'fixturenote', 'foreignKey' => 'event', 'title' => 'name']],
            ['key' => 'broken', 'label' => 'Kaputt', 'type' => 'linkedRecords', 'virtual' => true, 'config' => ['ctype' => 'fixturechild']],
            ['key' => 'contacts', 'label' => 'Kontakt', 'type' => 'linkedRecords', 'virtual' => true, 'config' => ['ctype' => 'fixturechild', 'foreignKey' => 'event', 'pick' => 'sponsor', 'sort' => 'sortOrder', 'defaultsFrom' => 'DefaultsFixture::picks', 'defaultsNotice' => 'Es gilt die Reihe:', 'defaultsButton' => 'Anpassen', 'addLabel' => '+ Person', 'createLabel' => '+ Neue Person']],
            ['key' => 'contactsBad', 'label' => 'Kontakt', 'type' => 'linkedRecords', 'virtual' => true, 'config' => ['ctype' => 'fixturechild', 'foreignKey' => 'event', 'pick' => 'sponsor', 'sort' => 'sortOrder', 'defaultsFrom' => 'Nope::nothing']],
        ]],
        'fixturechild' => ['key' => 'fixturechild', 'storage' => 'db', 'fields' => [
            ['key' => 'sponsor', 'label' => 'Sponsor', 'type' => 'relationSelect', 'config' => ['ctype' => 'fixturepicked']],
            ['key' => 'level', 'label' => 'Stufe', 'type' => 'dropDownList', 'items' => ['premium' => 'Premium-Partner', 'partner' => 'Partner']],
            ['key' => 'groupLabel', 'label' => 'Gruppe', 'type' => 'textInput'],
            ['key' => 'sortOrder', 'label' => 'Sortierung', 'type' => 'textInput'],
        ]],
        'fixturenote' => ['key' => 'fixturenote', 'storage' => 'db', 'fields' => [['key' => 'name', 'label' => 'Name', 'type' => 'textInput']]],
        'fixturepicked' => ['key' => 'fixturepicked', 'label' => 'Sponsoren', 'labelSingular' => 'Sponsor', 'storage' => 'db', 'fields' => [['key' => 'systitle', 'label' => 'Titel', 'type' => 'textInput']]],
    ];
    foreach ($elements as $ctype => $definition) {
        file_put_contents("$root/workspace/elements/$ctype.json", json_encode($definition));
    }

    /**
     * Fresh app with the fixture tables, optionally logged in with a role (null = guest).
     */
    function lrApp(mixed $role = 9, string $method = 'GET', array $server = []): \yii\web\Application
    {
        global $root;

        unset($_SERVER['HTTP_X_REQUESTED_WITH'], $_SERVER['HTTP_ACCEPT']);
        $_POST = [];

        $app = shortLinkApp([], ['REQUEST_METHOD' => $method] + $server, [
            'basePath' => $root,
            'vendorPath' => dirname(__DIR__) . '/vendor',
            'aliases' => ['@bower' => dirname(__DIR__) . '/vendor/bower-asset', '@npm' => dirname(__DIR__) . '/vendor/npm-asset'],
            'components' => [
                'assetManager' => ['basePath' => $root . '/web/assets', 'baseUrl' => '/assets'],
                'view' => [
                    'renderers' => [
                        'twig' => array_merge(ComponentsConfig::getConfig()['view']['renderers']['twig'], ['cachePath' => false]),
                    ],
                ],
            ],
        ]);
        Yii::setAlias('@webroot', $root . '/web');
        Yii::setAlias('@web', '');
        Yii::setAlias('@workspace', $root . '/workspace');

        if ($role !== null) {
            $app->user->setIdentity(new LinkedRecordsTestIdentity($role));
        }

        $db = $app->db;
        $db->createCommand('CREATE TABLE fixture (uuid varchar(36) PRIMARY KEY, title varchar(255), state integer)')->execute();
        $db->createCommand('CREATE TABLE fixturechild (uuid varchar(36) PRIMARY KEY, event varchar(36), sponsor varchar(36), level varchar(50), groupLabel varchar(100), sortOrder integer, state integer, created integer, updated integer)')->execute();
        $db->createCommand('CREATE TABLE fixturenote (uuid varchar(36) PRIMARY KEY, event varchar(36), name varchar(255), sort integer, state integer, created integer, updated integer)')->execute();
        $db->createCommand('CREATE TABLE fixturepicked (uuid varchar(36) PRIMARY KEY, systitle varchar(255), state integer)')->execute();
        $db->createCommand('CREATE TABLE translation (uuid varchar(36), source_model varchar(100), source_model_uuid varchar(36), source_model_attribute varchar(100), language varchar(10), translation text)')->execute();
        $db->createCommand('CREATE TABLE translation_meta (id integer primary key autoincrement, source_model varchar(100), source_model_uuid varchar(36), source_model_attribute varchar(100), language varchar(10), source_language varchar(10), source_hash varchar(64), output_hash varchar(64), model varchar(100), created integer)')->execute();

        $db->createCommand()->batchInsert('fixture', ['uuid', 'title', 'state'], [[PARENT_A, 'IHF 2026', 2], [PARENT_B, 'IHF 2025', 2]])->execute();
        $db->createCommand()->batchInsert('fixturepicked', ['uuid', 'systitle', 'state'], [
            ['pk1', 'Alpha AG', 2], ['pk2', 'Beta <b>GmbH</b>', 2], ['pk3', 'Gamma SA', 2], ['pk4', 'Delta AG', 2],
        ])->execute();
        $db->createCommand()->batchInsert('fixturechild', ['uuid', 'event', 'sponsor', 'level', 'groupLabel', 'sortOrder', 'state', 'created', 'updated'], [
            ['c1', PARENT_A, 'pk1', 'partner', null, 1, 2, 1, 1],
            ['c2', PARENT_A, 'pk2', 'partner', null, 2, 1, 1, 1],
            ['c3', PARENT_A, 'pk3', 'partner', 'Mécènes', 3, 2, 1, 1],
            ['cB', PARENT_B, 'pk1', 'partner', null, 1, 2, 1, 1],
        ])->execute();

        return $app;
    }

    function lrController(): LinkedRecordsController
    {
        return new LinkedRecordsController('linked-records', Yii::$app);
    }

    /**
     * Run one action through the filter chain (access, verbs, CSRF).
     *
     * @return mixed the action result, or the exception class
     */
    function lrRun(string $action, array $params, bool $csrf = false): mixed
    {
        $request = Yii::$app->request;
        $request->enableCsrfValidation = $csrf;
        if ($request->getIsPost()) {
            $request->setBodyParams($params);
        } else {
            $request->setQueryParams($params);
        }

        try {
            return lrController()->runAction($action);
        } catch (\Throwable $e) {
            return get_class($e);
        }
    }

    function lrResolve(string $ctype, string $field): mixed
    {
        try {
            return lrController()->resolveConfig($ctype, $field);
        } catch (\Throwable $e) {
            return get_class($e);
        }
    }

    function lrChild(string $uuid): ?array
    {
        $row = (new Query())->from('fixturechild')->where(['uuid' => $uuid])->one(Yii::$app->db);

        return $row === false ? null : $row;
    }

    $ctx = ['parentCtype' => 'fixture', 'field' => 'sponsors', 'parent' => PARENT_A];
    $bad = BadRequestHttpException::class;

    echo "resolveConfig\n";
    lrApp();
    $config = lrResolve('fixture', 'sponsors');
    check('returns a LinkedRecordsConfig', LinkedRecordsConfig::class, is_object($config) ? get_class($config) : $config);
    check('config from the field', ['fixturechild', 'event', 'sponsor', 'sortOrder', 2], is_object($config) ? [$config->ctype, $config->foreignKey, $config->pick, $config->sort, $config->collapseOver] : null);
    check('section items from the child definition', ['premium', 'partner'], is_object($config) ? array_keys($config->sectionItems) : null);
    check('a field of another type is a 400', $bad, lrResolve('fixture', 'title'));
    check('an unknown field is a 400', $bad, lrResolve('fixture', 'nope'));
    check('an unknown element is a 400', $bad, lrResolve('nosuchtype', 'sponsors'));
    check('a path in the element name is a 400', $bad, lrResolve('../elements/fixture', 'sponsors'));
    check('a misconfigured linkedRecords field is a 400', $bad, lrResolve('fixture', 'broken'));

    echo "\nAccess\n";
    // As the panel script sends them: AJAX, JSON accepted
    $xhr = ['HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest', 'HTTP_ACCEPT' => 'application/json'];
    lrApp(null, 'POST', $xhr);
    check('guest: add is refused with a 403', ForbiddenHttpException::class, lrRun('add', $ctx + ['section' => 'partner', 'pick' => 'pk2']));
    check('guest: nothing written', 4, (int)(new Query())->from('fixturechild')->count('*', Yii::$app->db));
    lrApp(null, 'GET', $xhr);
    check('guest: panel is refused with a 403', ForbiddenHttpException::class, lrRun('panel', $ctx));
    lrApp(null, 'POST');
    check('guest without JSON: add does not run (login redirect)', null, lrRun('add', $ctx + ['section' => 'partner', 'pick' => 'pk2']));
    check('guest without JSON: redirected', 302, Yii::$app->response->statusCode);
    check('guest without JSON: nothing written', 4, (int)(new Query())->from('fixturechild')->count('*', Yii::$app->db));
    lrApp(1, 'POST');
    check('role 1: state is refused', ForbiddenHttpException::class, lrRun('state', $ctx + ['uuids' => ['c1'], 'state' => 1]));
    check('role 1: nothing written', 2, (int)lrChild('c1')['state']);
    lrApp(9, 'POST');
    check('admin: POST without CSRF token is refused', $bad, lrRun('state', $ctx + ['uuids' => ['c1'], 'state' => 1], true));
    check('admin: nothing written without CSRF token', 2, (int)lrChild('c1')['state']);
    lrApp(9, 'GET');
    check('admin: add by GET is refused', \yii\web\MethodNotAllowedHttpException::class, lrRun('add', $ctx + ['section' => 'partner', 'pick' => 'pk2']));

    echo "\nRequest context\n";
    lrApp(9, 'POST');
    check('unknown parent is a 400', $bad, lrRun('add', ['parent' => 'p-none'] + $ctx + ['section' => 'partner', 'pick' => 'pk2']));
    check('missing parent is a 400', $bad, lrRun('add', ['parentCtype' => 'fixture', 'field' => 'sponsors', 'section' => 'partner', 'pick' => 'pk2']));
    check('non-linkedRecords field is a 400', $bad, lrRun('add', ['field' => 'title'] + $ctx + ['section' => 'partner', 'pick' => 'pk2']));
    check('unknown section is a 400', $bad, lrRun('add', $ctx + ['section' => 'gold', 'pick' => 'pk2']));
    check('unknown pick is a 400', $bad, lrRun('add', $ctx + ['section' => 'partner', 'pick' => 'pk-none']));
    check('missing pick is a 400', $bad, lrRun('add', $ctx + ['section' => 'partner']));
    check('nothing written by rejected adds', 4, (int)(new Query())->from('fixturechild')->count('*', Yii::$app->db));

    echo "\nadd\n";
    lrApp(9, 'POST');
    $added = lrRun('add', $ctx + ['section' => 'partner', 'subsection' => 'Mécènes', 'pick' => 'pk4']);
    $uuid = is_array($added) ? ($added['uuid'] ?? null) : null;
    $row = $uuid ? lrChild($uuid) : null;
    check('returns the new uuid', true, is_string($uuid) && $row !== null);
    check('row points at the parent, in the section and group, last, online', [PARENT_A, 'pk4', 'partner', 'Mécènes', 4, 2], $row ? [$row['event'], $row['sponsor'], $row['level'], $row['groupLabel'], (int)$row['sortOrder'], (int)$row['state']] : null);
    check('returns the edit url (overlay mode, for the side panel)', '/crelish/content/update?ctype=fixturechild&uuid=' . $uuid . '&overlay=1', is_array($added) ? ($added['editUrl'] ?? null) : null);
    $note = lrRun('add', ['field' => 'notes'] + $ctx + ['section' => '']);
    check('without pick a bare child is created, offline', [PARENT_A, 1], is_array($note) ? array_map(fn($v) => is_numeric($v) ? (int)$v : $v, array_values((new Query())->select(['event', 'state'])->from('fixturenote')->where(['uuid' => $note['uuid']])->one(Yii::$app->db))) : $note);

    // An already linked record: a friendly 409, not a database error (unique index in production)
    lrApp(9, 'POST', $xhr);
    $conflict = null;
    try {
        Yii::$app->request->enableCsrfValidation = false;
        Yii::$app->request->setBodyParams($ctx + ['section' => 'partner', 'pick' => 'pk1']);
        lrController()->runAction('add');
    } catch (\Throwable $e) {
        $conflict = $e;
    }
    check('already linked: 409', \yii\web\ConflictHttpException::class, $conflict ? get_class($conflict) : null);
    check('already linked: message for the editor', 'Dieser Eintrag ist schon verknüpft.', $conflict?->getMessage());
    check('already linked: nothing written', 4, (int)(new Query())->from('fixturechild')->count('*', Yii::$app->db));

    echo "\nstate\n";
    lrApp(9, 'POST');
    check('switches rows', ['changed' => 2], lrRun('state', $ctx + ['uuids' => ['c1', 'c3'], 'state' => '1']));
    check('both offline', [1, 1], [(int)lrChild('c1')['state'], (int)lrChild('c3')['state']]);
    check('state other than 1/2 is a 400', $bad, lrRun('state', $ctx + ['uuids' => ['c1'], 'state' => '0']));
    check('uuids must be a list', $bad, lrRun('state', $ctx + ['uuids' => 'c1', 'state' => '2']));
    check('a row of another parent is refused', ForbiddenHttpException::class, lrRun('state', $ctx + ['uuids' => ['c2', 'cB'], 'state' => '1']));
    check('nothing written: own row', 1, (int)lrChild('c2')['state']);
    check('nothing written: foreign row', 2, (int)lrChild('cB')['state']);

    echo "\nreorder\n";
    lrApp(9, 'POST');
    check('reorders and moves', ['ok' => true], lrRun('reorder', $ctx + ['section' => 'premium', 'subsection' => '', 'uuids' => ['c3', 'c1']]));
    check('rows moved with sort 1..n', [['premium', null, 1], ['premium', null, 2]], array_map(fn($u) => [lrChild($u)['level'], lrChild($u)['groupLabel'], (int)lrChild($u)['sortOrder']], ['c3', 'c1']));
    check('a foreign row in the list is refused', ForbiddenHttpException::class, lrRun('reorder', $ctx + ['section' => 'partner', 'subsection' => '', 'uuids' => ['c2', 'cB']]));
    check('nothing written: own row', ['partner', 2], [lrChild('c2')['level'], (int)lrChild('c2')['sortOrder']]);
    check('nothing written: foreign row', ['partner', 1], [lrChild('cB')['level'], (int)lrChild('cB')['sortOrder']]);
    check('unknown section is a 400', $bad, lrRun('reorder', $ctx + ['section' => 'gold', 'uuids' => ['c2']]));

    echo "\nsort\n";
    lrApp(9, 'POST');
    lrRun('reorder', $ctx + ['section' => 'partner', 'subsection' => '', 'uuids' => ['c2', 'c1']]);
    check('sorts a section enabled for it', ['changed' => 2], lrRun('sort', $ctx + ['section' => 'partner']));
    check('alphabetical: Alpha before Beta', [1, 2], [(int)lrChild('c1')['sortOrder'], (int)lrChild('c2')['sortOrder']]);
    check('a section without alphaSort is a 400', $bad, lrRun('sort', $ctx + ['section' => 'premium']));
    check('unknown section is a 400', $bad, lrRun('sort', $ctx + ['section' => 'gold']));
    check('no section is a 400', $bad, lrRun('sort', $ctx + ['section' => '']));
    check('another parent is untouched', 1, (int)lrChild('cB')['sortOrder']);
    lrApp(9);
    check('GET is refused', \yii\web\MethodNotAllowedHttpException::class, lrRun('sort', $ctx + ['section' => 'partner']));

    echo "\ndefaults\n";
    const PARENT_C = 'p0000000-0000-4000-8000-00000000000c';
    $cctx = ['parentCtype' => 'fixture', 'field' => 'contacts', 'parent' => PARENT_C];
    $widgetFor = fn(string $key, ?string $uuid) => LinkedRecords::widget(['model' => (object)['uuid' => $uuid, 'ctype' => 'fixture'], 'formKey' => $key, 'data' => null, 'field' => json_decode(json_encode(array_values(array_filter($elements['fixture']['fields'], fn($f) => $f['key'] === $key))[0]))]);
    lrApp(9);
    Yii::$app->db->createCommand()->insert('fixture', ['uuid' => PARENT_C, 'title' => 'FBC 2027', 'state' => 2])->execute();
    DefaultsFixture::$picks = ['pk1', 'pk2'];
    $html = lrRun('panel', $cctx);
    $html = is_string($html) ? $html : '';
    check('panel without online row shows the defaults', true, str_contains($html, 'class="lr-defaults"') && str_contains($html, 'Alpha AG') && str_contains($html, 'data-lr-action="adopt"'));
    check('defaults block: notice and button text from the field', true, str_contains($html, 'Es gilt die Reihe:') && str_contains($html, '>Anpassen<'));
    check('defaults titles are escaped', true, str_contains($html, 'Beta &lt;b&gt;GmbH&lt;/b&gt;'));
    DefaultsFixture::$picks = [];
    $htmlEmptyDefaults = lrRun('panel', $cctx);
    check('empty defaults: no block', false, str_contains((string)$htmlEmptyDefaults, 'lr-defaults'));
    DefaultsFixture::$calls = 0;
    $htmlNew = $widgetFor('contacts', null);
    check('unsaved parent: only the save note, callable not called', [true, false, 0], [str_contains($htmlNew, 'Erst speichern'), str_contains($htmlNew, 'lr-defaults'), DefaultsFixture::$calls]);
    // Editors in other languages: the field's texts come from the project's element-text catalog
    @mkdir("$root/messages/fr", 0777, true);
    file_put_contents("$root/messages/fr/elements.php", '<?php return ' . var_export(['Es gilt die Reihe:' => 'La série s\'applique :', 'Anpassen' => 'Adapter', '+ Person' => '+ Personne', '+ Neue Person' => '+ Nouvelle personne'], true) . ';');
    \giantbits\crelish\components\CrelishElementTexts::reset();
    DefaultsFixture::$picks = ['pk1'];
    Yii::$app->language = 'fr';
    $htmlFr = $widgetFor('contacts', PARENT_C);
    Yii::$app->language = 'de';
    \giantbits\crelish\components\CrelishElementTexts::reset();
    check('panel texts in the editor language', [true, true, true, true], [str_contains($htmlFr, 'La série s&#039;applique :') || str_contains($htmlFr, "La série s'applique :"), str_contains($htmlFr, '>Adapter<'), str_contains($htmlFr, '+ Personne'), str_contains($htmlFr, '+ Nouvelle personne')]);
    $collected = \giantbits\crelish\components\CrelishElementTexts::collect(json_decode(json_encode($elements['fixture'])));
    check('the catalog collector finds the panel texts', [true, true, true, true], array_map(fn($t) => in_array($t, $collected, true), ['Es gilt die Reihe:', 'Anpassen', '+ Person', '+ Neue Person']));
    $htmlBad = $widgetFor('contactsBad', PARENT_C);
    check('misconfigured defaultsFrom shows the config error', true, str_contains($htmlBad, 'lr-config-error'));
    lrApp(9, 'POST');
    Yii::$app->db->createCommand()->insert('fixture', ['uuid' => PARENT_C, 'title' => 'FBC 2027', 'state' => 2])->execute();
    DefaultsFixture::$picks = ['pk1', 'pk2'];
    $adoptResponse = lrRun('adopt', $cctx);
    check('adopt endpoint', ['added' => 2, 'online' => 0], $adoptResponse);
    $htmlAfterAdopt = $widgetFor('contacts', PARENT_C);
    check('panel with an online row has no defaults block', false, str_contains($htmlAfterAdopt, 'lr-defaults'));
    check('adopted rows are listed', true, str_contains($htmlAfterAdopt, 'Alpha AG') && str_contains($htmlAfterAdopt, 'data-lr-switch'));
    check('adopt on a field without defaultsFrom is 400', $bad, lrRun('adopt', $ctx));
    // Two clicks at once: the second insert hits the unique index (simulated by a trigger) -> 409, nothing written
    lrApp(9, 'POST');
    Yii::$app->db->createCommand()->insert('fixture', ['uuid' => PARENT_C, 'title' => 'FBC 2027', 'state' => 2])->execute();
    Yii::$app->db->getMasterPdo()->exec("CREATE TRIGGER lr_race BEFORE INSERT ON fixturechild WHEN NEW.sponsor = 'pk2' BEGIN SELECT RAISE(ABORT, 'UNIQUE constraint failed: fixturechild.event, fixturechild.sponsor'); END");
    DefaultsFixture::$picks = ['pk1', 'pk2'];
    $before = (int)(new Query())->from('fixturechild')->count('*', Yii::$app->db);
    check('adopt racing another click: 409', \yii\web\ConflictHttpException::class, lrRun('adopt', $cctx));
    check('adopt racing another click: nothing written', $before, (int)(new Query())->from('fixturechild')->count('*', Yii::$app->db));
    check('adopt is POST only', ['POST'], lrController()->behaviors()['verbs']['actions']['adopt'] ?? null);
    lrApp(null, 'POST', $xhr);
    check('guest: adopt is refused with a 403', ForbiddenHttpException::class, lrRun('adopt', $ctx));
    $urls = preg_match('/data-urls="([^"]*)"/', $html, $m) ? json_decode(html_entity_decode($m[1]), true) : null;
    check('adopt endpoint in the markup', '/crelish/linked-records/adopt', $urls['adopt'] ?? null);

    echo "\nremove\n";
    lrApp(9, 'POST');
    check('a foreign row is refused', ForbiddenHttpException::class, lrRun('remove', $ctx + ['uuid' => 'cB']));
    check('foreign row still there', true, lrChild('cB') !== null);
    check('removes an own row', ['removed' => true], lrRun('remove', $ctx + ['uuid' => 'c2']));
    check('own row gone', null, lrChild('c2'));

    echo "\nsearch\n";
    lrApp(9);
    check('finds picked records by title', [['uuid' => 'pk4', 'title' => 'Delta AG']], lrRun('search', $ctx + ['q' => 'Delta']));
    check('records already linked to this parent are not offered', [], lrRun('search', $ctx + ['q' => 'Alph']));
    check('records linked only to another parent are offered', [['uuid' => 'pk2', 'title' => 'Beta <b>GmbH</b>']], lrRun('search', ['parent' => PARENT_B] + $ctx + ['q' => 'Beta']));

    echo "\npanel endpoint\n";
    lrApp(9);
    $html = lrRun('panel', $ctx);
    check('returns html', true, is_string($html) && str_contains($html, 'data-lr-root'));
    check('response is html', \yii\web\Response::FORMAT_HTML, Yii::$app->response->format);
    $html = is_string($html) ? $html : '';
    check('lists every section in declared order', true, (strpos($html, 'Premium-Partner') ?: PHP_INT_MAX) < (strpos($html, '>Partner<') ?: -1));
    check('row titles from the picked records', true, str_contains($html, 'Alpha AG') && str_contains($html, 'Gamma SA'));
    check('titles are escaped', true, str_contains($html, 'Beta &lt;b&gt;GmbH&lt;/b&gt;') && !str_contains($html, '<b>GmbH'));
    check('foreign rows are not listed', false, str_contains($html, 'data-uuid="cB"'));
    check('named group heading', true, str_contains($html, 'Mécènes'));
    check('one top-level list per section, also when it has rows', 1, substr_count($html, 'data-section="partner" data-subsection=""'));
    check('empty section still has a list to drop into', 1, substr_count($html, 'data-section="premium" data-subsection=""'));
    check('named group list', 1, substr_count($html, 'data-section="partner" data-subsection="Mécènes"'));
    check('custom add label', true, str_contains($html, '+ Sponsor'));
    check('add group control', true, str_contains($html, '+ Gruppe'));
    check('bulk switches', true, str_contains($html, 'Alle online') && str_contains($html, 'Alle offline'));
    check('A-Z button only in the sections enabled for it', 1, substr_count($html, 'data-lr-action="sort-alpha"'));
    check('A-Z button sits in the partner section', 1, preg_match('/data-section="partner">\\s*<header[^>]*>(?:(?!<\\/header>).)*data-lr-action="sort-alpha"/s', $html));
    check('section over collapseOver starts collapsed', 1, preg_match('/class="lr-section[^"]*is-collapsed[^"]*"[^>]*data-section="partner"/', $html));
    check('empty section is not collapsed', 0, preg_match('/class="lr-section[^"]*is-collapsed[^"]*"[^>]*data-section="premium"/', $html));
    check('offline row is marked', 1, preg_match('/class="lr-row[^"]*is-offline[^"]*"[^>]*data-uuid="c2"/', $html));
    check('edit link to the child form in overlay mode', true, str_contains($html, 'href="/crelish/content/update?ctype=fixturechild&amp;uuid=c1&amp;overlay=1"'));
    check('edit links open in the side panel, not a new tab', false, str_contains($html, 'target="_blank"'));
    check('edit links are marked for the side panel', 3, substr_count($html, 'data-lr-action="edit"'));
    check('create link for the picked type in overlay mode', 1, preg_match('/<a [^>]*data-lr-create[^>]*href="\/crelish\/content\/create\?ctype=fixturepicked&amp;overlay=1"|<a [^>]*href="\/crelish\/content\/create\?ctype=fixturepicked&amp;overlay=1"[^>]*data-lr-create/', $html));
    check('create link label from the picked element', true, str_contains($html, 'Neuen Sponsor anlegen'));
    check('one create link (in the picker)', 1, substr_count($html, 'data-lr-create'));
    check('no browser dialogs', false, str_contains($html, 'confirm(') || str_contains($html, 'alert('));
    check('no form inputs that the parent form would post', 0, preg_match('/<(input|select|textarea)[^>]*\sname=/', $html));
    check('buttons never submit the parent form', 0, preg_match('/<button(?![^>]*type="button")/', $html));
    lrApp(9);
    $notes = lrRun('panel', ['field' => 'notes'] + $ctx);
    check('without pick and section: default add label', true, is_string($notes) && str_contains($notes, '+ Eintrag') && !str_contains($notes, '+ Gruppe'));
    check('without pick: no create link', false, is_string($notes) && str_contains($notes, 'data-lr-create'));

    echo "\ncreate url and label\n";
    lrApp(9);
    $sponsorsConfig = lrResolve('fixture', 'sponsors');
    $notesConfig = lrResolve('fixture', 'notes');
    check('createUrl: create form of the picked type in overlay mode', '/crelish/content/create?ctype=fixturepicked&overlay=1', LinkedRecords::createUrl($sponsorsConfig));
    check('createUrl: null without pick', null, LinkedRecords::createUrl($notesConfig));
    check('createLabel: from labelSingular', 'Neuen Sponsor anlegen', LinkedRecords::createLabel($sponsorsConfig));
    check('createLabel: null without pick', null, LinkedRecords::createLabel($notesConfig));
    $pickedJson = "$root/workspace/elements/fixturepicked.json";
    $withLabel = $elements['fixturepicked'];
    unset($withLabel['labelSingular']);
    $withLabel['label'] = 'Firma';
    file_put_contents($pickedJson, json_encode($withLabel));
    check('createLabel: falls back to the label', 'Neuen Firma anlegen', LinkedRecords::createLabel($sponsorsConfig));
    unset($withLabel['label']);
    file_put_contents($pickedJson, json_encode($withLabel));
    check('createLabel: without any label a generic one', 'Neuen Eintrag anlegen', LinkedRecords::createLabel($sponsorsConfig));
    file_put_contents($pickedJson, json_encode($elements['fixturepicked']));
    // German gender cannot be derived from the label ("Neues Hotel"): the field may set the wording
    $labelled = json_decode(json_encode($sponsorsField));
    $labelled->config->createLabel = '+ Neues Hotel anlegen';
    $labelledHtml = LinkedRecords::widget(['model' => (object)['uuid' => PARENT_A, 'ctype' => 'fixture'], 'formKey' => 'sponsors', 'data' => null, 'field' => $labelled]);
    check('config.createLabel overrides the create link text', true, str_contains($labelledHtml, '+ Neues Hotel anlegen') && !str_contains($labelledHtml, 'Neuen Sponsor anlegen'));

    echo "\nWidget\n";
    lrApp(9);
    $field = json_decode(json_encode($sponsorsField));
    $render = function (?string $uuid) use ($field): string {
        try {
            return LinkedRecords::widget(['model' => (object)['uuid' => $uuid, 'ctype' => 'fixture'], 'formKey' => 'sponsors', 'data' => null, 'field' => $field]);
        } catch (\Throwable $e) {
            return 'ERROR ' . get_class($e) . ': ' . $e->getMessage();
        }
    };
    $unsaved = $render(null);
    check('unsaved parent: renders', false, str_starts_with($unsaved, 'ERROR'));
    check('unsaved parent: save first message', true, str_contains($unsaved, 'Erst speichern, dann Einträge hinzufügen.'));
    check('unsaved parent: no sections', false, str_contains($unsaved, 'lr-section'));
    check('unsaved parent: field label', true, str_contains($unsaved, 'Sponsoren'));
    $saved = $render(PARENT_A);
    check('saved parent: renders', false, str_starts_with($saved, 'ERROR'));
    check('saved parent: sections', true, str_contains($saved, 'Premium-Partner') && str_contains($saved, 'Alpha AG'));
    $urls = preg_match('/data-urls="([^"]*)"/', $saved, $m) ? json_decode(html_entity_decode($m[1]), true) : null;
    check('saved parent: endpoints in the markup', ['/crelish/linked-records/panel', '/crelish/linked-records/reorder', '/crelish/linked-records/sort'], [$urls['panel'] ?? null, $urls['reorder'] ?? null, $urls['sort'] ?? null]);
    check('saved parent: parent context in the markup', true, str_contains($saved, 'data-parent-ctype="fixture"') && str_contains($saved, 'data-field="sponsors"') && str_contains($saved, 'data-parent="' . PARENT_A . '"'));
    $bundle = Yii::$app->view->assetBundles[\giantbits\crelish\plugins\linkedrecords\LinkedRecordsAsset::class] ?? null;
    check('asset bundle registered', true, $bundle !== null);
    check('script published', true, $bundle !== null && is_file($bundle->basePath . '/linkedrecords.js'));
    check('stylesheet published', true, $bundle !== null && is_file($bundle->basePath . '/linkedrecords.css'));
    check('no php files published', [], $bundle !== null ? glob($bundle->basePath . '/*.php') : null);
    $broken = json_decode(json_encode($elements['fixture']['fields'][3]));
    $brokenHtml = LinkedRecords::widget(['model' => (object)['uuid' => PARENT_A, 'ctype' => 'fixture'], 'formKey' => 'broken', 'data' => null, 'field' => $broken]);
    check('misconfigured field: the form still renders, the panel says why', true, str_contains($brokenHtml, 'foreignKey'));

    echo "\nAsset positions next to the CMS layout\n";
    // The edit form renders the field (and its bundle) first; the layout then
    // registers CrelishAsset, whose jsOptions put it and YiiAsset in the head
    // (views/layouts/crelish.twig). Both orders must be accepted by the View.
    $layoutOrders = [
        'field first, then the layout (as in the edit form)' => [true, false],
        'layout first, then the field' => [false, true],
    ];
    foreach ($layoutOrders as $name => [$fieldFirst, $layoutFirst]) {
        lrApp(9);
        // CrelishAsset as declared (depends, jsOptions), without publishing its files
        Yii::$app->assetManager->bundles = [\giantbits\crelish\CrelishAsset::class => ['sourcePath' => null, 'css' => [], 'js' => []]];
        $view = Yii::$app->view;
        try {
            if ($layoutFirst) {
                \giantbits\crelish\CrelishAsset::register($view);
            }
            $html = LinkedRecords::widget(['model' => (object)['uuid' => PARENT_A, 'ctype' => 'fixture'], 'formKey' => 'sponsors', 'data' => null, 'field' => $field]);
            if ($fieldFirst) {
                \giantbits\crelish\CrelishAsset::register($view);
            }
            ob_start();
            $view->beginPage();
            echo '<html><head>';
            $view->head();
            echo '</head><body>';
            $view->beginBody();
            echo $html;
            $view->endBody();
            echo '</body></html>';
            $view->endPage();
            $page = ob_get_clean();
            $result = 'ok';
        } catch (\Throwable $e) {
            $page = '';
            $result = get_class($e) . ': ' . $e->getMessage();
        }
        check("$name: no asset position conflict", 'ok', $result);
        $yii = strpos($page, '/yii.js');
        $panelJs = strpos($page, '/linkedrecords.js');
        check("$name: panel script after yii.js", true, $yii !== false && $panelJs !== false && $yii < $panelJs);
    }

    shortLinkDone();
}
