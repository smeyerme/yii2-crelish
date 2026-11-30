<?php

/**
 * DeepClone: copies a record with the records that point at it, offline.
 *
 * Run with:  php tests/DeepCloneTest.php
 */

declare(strict_types=1);

require __DIR__ . '/shortlink/bootstrap.php';

use giantbits\crelish\components\DeepClone\DeepClone;
use giantbits\crelish\components\DeepClone\DeepCloneResult;
use yii\base\InvalidConfigException;
use yii\db\Query;

final class CloneHooks
{
    public static ?array $seen = null;

    public static function ok(array $source, array $copy, array $input, DeepCloneResult $result): void
    {
        self::$seen = compact('source', 'copy', 'input');
        $result->messages[] = 'hook ran';
    }

    public static function boom(array $source, array $copy, array $input, DeepCloneResult $result): void
    {
        throw new RuntimeException('hook failed');
    }

    public static function defaults(array $sourceRow): array
    {
        return ['name' => $sourceRow['name'] . ' (copy)'];
    }
}

/** Column that json-encodes strings on insert, like Yii's MySQL JsonColumnSchema does */
class EncodingColumn extends \yii\db\ColumnSchema
{
    public function dbTypecast($value)
    {
        return is_string($value) ? json_encode($value) : $value;
    }
}

class EncodingSqliteSchema extends \yii\db\sqlite\Schema
{
    protected function loadTableSchema($name)
    {
        $table = parent::loadTableSchema($name);
        foreach ($table?->columns ?? [] as $key => $column) {
            if (strtolower($column->dbType) === 'json') {
                $replacement = new EncodingColumn();
                foreach (get_object_vars($column) as $prop => $value) {
                    $replacement->$prop = $value;
                }
                $table->columns[$key] = $replacement;
            }
        }

        return $table;
    }
}

/** Counts table schema loads (a refresh reloads) */
class CountingSqliteSchema extends \yii\db\sqlite\Schema
{
    public static array $loads = [];

    protected function loadTableSchema($name)
    {
        self::$loads[$name] = (self::$loads[$name] ?? 0) + 1;

        return parent::loadTableSchema($name);
    }
}

shortLinkApp();
$db = Yii::$app->db;

$db->createCommand('CREATE TABLE edition (uuid varchar(36) PRIMARY KEY, name varchar(100), state integer, created integer, updated integer)')->execute();
$db->createCommand('CREATE TABLE sponsorlink (uuid varchar(36) PRIMARY KEY, edition varchar(36), label varchar(100), state integer, created integer, updated integer)')->execute();
$db->createCommand('CREATE TABLE edition_person (id integer primary key autoincrement, edition varchar(36), person varchar(36))')->execute();
$db->createCommand('CREATE TABLE translation (uuid varchar(36), source_model varchar(100), source_model_uuid varchar(36), source_model_attribute varchar(100), language varchar(10), translation text)')->execute();
$db->createCommand('CREATE TABLE translation_meta (id integer primary key autoincrement, source_model varchar(100), source_model_uuid varchar(36), source_model_attribute varchar(100), language varchar(10), source_language varchar(10), source_hash varchar(64), output_hash varchar(64), model varchar(100), created integer)')->execute();

$db->createCommand()->insert('edition', ['uuid' => 'E1', 'name' => 'Main', 'state' => 2, 'created' => 1, 'updated' => 1])->execute();
foreach ([['L1', 2], ['L2', 2], ['L3', 1]] as [$u, $s]) {
    $db->createCommand()->insert('sponsorlink', ['uuid' => $u, 'edition' => 'E1', 'label' => "label $u", 'state' => $s, 'created' => 1, 'updated' => 1])->execute();
}
$db->createCommand()->insert('edition_person', ['edition' => 'E1', 'person' => 'P1'])->execute();
foreach ([['E1', 'name', 'en'], ['E1', 'name', 'fr'], ['L1', 'label', 'en']] as $i => [$u, $a, $l]) {
    $db->createCommand()->insert('translation', ['uuid' => "T$i", 'source_model' => 'x', 'source_model_uuid' => $u, 'source_model_attribute' => $a, 'language' => $l, 'translation' => "tr $i"])->execute();
}
$db->createCommand()->insert('translation_meta', ['source_model' => 'x', 'source_model_uuid' => 'E1', 'source_model_attribute' => 'name', 'language' => 'en', 'source_language' => 'de', 'source_hash' => 'a', 'output_hash' => 'b', 'model' => 'm', 'created' => 5])->execute();

$tableFor = fn(string $ctype): string => $ctype;
$count = fn(string $t): int => (int)(new Query())->from($t)->count('*', $db);
$snapshot = fn() => array_map($count, ['edition', 'sponsorlink', 'edition_person', 'translation', 'translation_meta']);

$config = fn(array $c) => (object)$c;
$full = [
    'deep' => true,
    'children' => [(object)['ctype' => 'sponsorlink', 'foreignKey' => 'edition']],
    'junctions' => [(object)['table' => 'edition_person', 'foreignKey' => 'edition']],
    'hook' => 'CloneHooks::ok',
    'defaults' => 'CloneHooks::defaults',
];

$svc = new DeepClone($db, $tableFor);

echo "run\n";
$result = $svc->run('edition', $config($full), 'E1', ['startDate' => '2027-01-01']);
$new = $result->newUuid;
$parent = (new Query())->from('edition')->where(['uuid' => $new])->one($db);
check('parent copied with new uuid', true, $parent !== false && $new !== 'E1' && strlen($new) === 36);
check('parent offline', 1, (int)$parent['state']);
check('parent keeps data', 'Main', $parent['name']);
check('parent timestamps fresh', true, (int)$parent['created'] > 1 && (int)$parent['updated'] > 1);
$links = (new Query())->from('sponsorlink')->where(['edition' => $new])->all($db);
check('three links copied', 3, count($links));
check('all links offline', [1, 1, 1], array_map(fn($r) => (int)$r['state'], $links));
check('links have new uuids', 0, count(array_intersect(array_column($links, 'uuid'), ['L1', 'L2', 'L3'])));
check('source parent unchanged', [2, 1], [(int)(new Query())->select('state')->from('edition')->where(['uuid' => 'E1'])->scalar($db), (int)(new Query())->select('updated')->from('edition')->where(['uuid' => 'E1'])->scalar($db)]);
check('source links unchanged', [2, 2, 1], array_map('intval', (new Query())->select('state')->from('sponsorlink')->where(['edition' => 'E1'])->orderBy('uuid')->column($db)));
$junction = (new Query())->from('edition_person')->where(['edition' => $new])->all($db);
check('junction copied', ['P1'], array_column($junction, 'person'));
check('junction got a fresh id', true, (int)$junction[0]['id'] !== 1);
check('translations copied to new uuids', 3, (int)(new Query())->from('translation')->where(['source_model_uuid' => array_merge([$new], array_column($links, 'uuid'))])->count('*', $db));
check('distinct translation uuids', 6, (int)(new Query())->select('uuid')->distinct()->from('translation')->count('*', $db));
check('meta copied', 1, (int)(new Query())->from('translation_meta')->where(['source_model_uuid' => $new])->count('*', $db));
check('counts per child ctype', 3, $result->counts['sponsorlink']);
check('hook received input', '2027-01-01', CloneHooks::$seen['input']['startDate']);
check('hook received source and copy rows', ['E1', $new], [CloneHooks::$seen['source']['uuid'], CloneHooks::$seen['copy']['uuid']]);
check('hook can add messages', ['hook ran'], $result->messages);
check('defaults callable', ['name' => 'Main (copy)'], $svc->defaults($config($full), ['name' => 'Main']));
check('defaults without callable', [], $svc->defaults($config(['deep' => true]), ['name' => 'Main']));

echo "\nrollback\n";
$before = $snapshot();
$threw = false;
try {
    $svc->run('edition', $config(['hook' => 'CloneHooks::boom'] + $full), 'E1');
} catch (RuntimeException $e) {
    $threw = $e->getMessage() === 'hook failed';
}
check('throwing hook is rethrown', true, $threw);
check('tables exactly as before', $before, $snapshot());

echo "\nconfig\n";
foreach (['no deep' => ['deep' => false], 'missing hook' => ['deep' => true, 'hook' => 'Nope::nope'], 'missing defaults' => ['deep' => true, 'defaults' => 'Nope::nope']] as $name => $bad) {
    $threw = false;
    try {
        $svc->run('edition', $config($bad), 'E1');
    } catch (InvalidConfigException) {
        $threw = true;
    }
    check("$name throws InvalidConfigException", true, $threw);
}
check('nothing written by rejected configs', $before, $snapshot());

echo "\nno translation tables\n";
$db->createCommand('DROP TABLE translation')->execute();
$db->createCommand('DROP TABLE translation_meta')->execute();
$r = $svc->run('edition', $config(['deep' => true, 'children' => $full['children']]), 'E1');
check('works without translation tables', 3, $r->counts['sponsorlink']);

echo "\njson columns stay byte-identical\n";
$jdb = new \yii\db\Connection(['dsn' => 'sqlite::memory:', 'schemaMap' => ['sqlite' => EncodingSqliteSchema::class]]);
$jdb->createCommand('CREATE TABLE edition (uuid varchar(36) PRIMARY KEY, event_days json, state integer)')->execute();
$jdb->createCommand('CREATE TABLE sponsorlink (uuid varchar(36) PRIMARY KEY, edition varchar(36), meta json, state integer)')->execute();
$jdb->createCommand('CREATE TABLE edition_person (id integer primary key autoincrement, edition varchar(36), extra json)')->execute();
$doubleEncoded = json_encode(json_encode(['a' => 1, 'b' => 'x']));
$jdb->createCommand('INSERT INTO edition (uuid, event_days, state) VALUES (:u, :j, 2)', [':u' => 'J1', ':j' => $doubleEncoded])->execute();
$jdb->createCommand('INSERT INTO sponsorlink (uuid, edition, meta, state) VALUES (\'JL\', \'J1\', :j, 2)', [':j' => $doubleEncoded])->execute();
$jdb->createCommand('INSERT INTO edition_person (edition, extra) VALUES (\'J1\', :j)', [':j' => $doubleEncoded])->execute();
$jr = (new DeepClone($jdb, $tableFor))->run('edition', $config($full + []) , 'J1');
$raw = fn(string $sql, array $p) => $jdb->createCommand($sql, $p)->queryScalar();
check('parent json untouched', $doubleEncoded, $raw('SELECT event_days FROM edition WHERE uuid = :u', [':u' => $jr->newUuid]));
check('child json untouched', $doubleEncoded, $raw('SELECT meta FROM sponsorlink WHERE edition = :u', [':u' => $jr->newUuid]));
check('junction json untouched', $doubleEncoded, $raw('SELECT extra FROM edition_person WHERE edition = :u', [':u' => $jr->newUuid]));

echo "\neach table schema read once per clone\n";
$cdb = new \yii\db\Connection(['dsn' => 'sqlite::memory:', 'schemaMap' => ['sqlite' => CountingSqliteSchema::class]]);
$cdb->createCommand('CREATE TABLE edition (uuid varchar(36) PRIMARY KEY, name varchar(100), state integer, created integer, updated integer)')->execute();
$cdb->createCommand('CREATE TABLE sponsorlink (uuid varchar(36) PRIMARY KEY, edition varchar(36), label varchar(100), state integer, created integer, updated integer)')->execute();
$cdb->createCommand('CREATE TABLE edition_person (id integer primary key autoincrement, edition varchar(36), person varchar(36))')->execute();
$cdb->createCommand('CREATE TABLE translation (uuid varchar(36), source_model varchar(100), source_model_uuid varchar(36), source_model_attribute varchar(100), language varchar(10), translation text)')->execute();
$cdb->createCommand('CREATE TABLE translation_meta (id integer primary key autoincrement, source_model varchar(100), source_model_uuid varchar(36), source_model_attribute varchar(100), language varchar(10), source_language varchar(10), source_hash varchar(64), output_hash varchar(64), model varchar(100), created integer)')->execute();
$cdb->createCommand()->insert('edition', ['uuid' => 'C1', 'name' => 'Main', 'state' => 2])->execute();
for ($i = 0; $i < 20; $i++) {
    $cdb->createCommand()->insert('sponsorlink', ['uuid' => "CL$i", 'edition' => 'C1', 'state' => 2])->execute();
}
$cdb->createCommand()->insert('edition_person', ['edition' => 'C1', 'person' => 'P1'])->execute();
CountingSqliteSchema::$loads = [];
$cr = (new DeepClone($cdb, $tableFor))->run('edition', $config(['deep' => true, 'children' => $full['children'], 'junctions' => $full['junctions']]), 'C1');
check('20 rows copied', 20, $cr->counts['sponsorlink']);
ksort(CountingSqliteSchema::$loads);
check('one schema load per table', ['edition' => 1, 'edition_person' => 1, 'sponsorlink' => 1, 'translation' => 1, 'translation_meta' => 1], CountingSqliteSchema::$loads);
CountingSqliteSchema::$loads = [];
(new DeepClone($cdb, $tableFor))->run('edition', $config(['deep' => true, 'children' => $full['children']]), 'C1');
check('a second clone reads the schemas fresh', 1, CountingSqliteSchema::$loads['sponsorlink'] ?? 0);

shortLinkDone();
