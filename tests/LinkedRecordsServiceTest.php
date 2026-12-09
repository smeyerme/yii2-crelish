<?php

/**
 * LinkedRecordsService: records that point at a parent record, grouped into
 * sections and groups, with add / state / reorder / remove.
 *
 * Run with:  php tests/LinkedRecordsServiceTest.php
 */

declare(strict_types=1);

require __DIR__ . '/shortlink/bootstrap.php';

use giantbits\crelish\components\LinkedRecords\LinkedRecordsConfig;
use giantbits\crelish\components\LinkedRecords\LinkedRecordsService;

/** defaultsFrom target of the "defaults" block. */
final class DefaultsFixture
{
    public static array $picks = [];

    public static function picks(string $parent): array
    {
        return self::$picks;
    }

    public static function boom(string $parent): array
    {
        throw new \RuntimeException('series lookup failed');
    }
}

shortLinkApp();
$db = Yii::$app->db;

$db->createCommand('CREATE TABLE parent (uuid varchar(36) PRIMARY KEY)')->execute();
$db->createCommand('CREATE TABLE child (uuid varchar(36) PRIMARY KEY, event varchar(36), sponsor varchar(36), sponsorLevel varchar(50), groupLabel varchar(100), sortOrder integer, state integer, created integer, updated integer, label varchar(100) NOT NULL, weight integer NOT NULL)')->execute();
$db->createCommand('CREATE TABLE picked (uuid varchar(36) PRIMARY KEY, systitle varchar(255), state integer)')->execute();
$db->createCommand('CREATE TABLE translation (uuid varchar(36), source_model varchar(100), source_model_uuid varchar(36), source_model_attribute varchar(100), language varchar(10), translation text)')->execute();
$db->createCommand('CREATE TABLE translation_meta (id integer primary key autoincrement, source_model varchar(100), source_model_uuid varchar(36), source_model_attribute varchar(100), language varchar(10), source_language varchar(10), source_hash varchar(64), output_hash varchar(64), model varchar(100), created integer)')->execute();

$definition = (object)['fields' => [
    (object)['key' => 'sponsor', 'type' => 'relationSelect'],
    (object)['key' => 'sponsorLevel', 'type' => 'dropDownList', 'items' => (object)[
        'premium' => 'Premium-Partner', 'partner' => 'Partner', 'sponsor' => 'Sponsor', 'media' => 'Medienpartner', 'supporter' => 'Unterstützer',
    ]],
]];
$field = fn(array $config) => (object)['key' => 'sponsors', 'type' => 'linkedRecords', 'config' => (object)$config];
$full = ['ctype' => 'eventsponsor', 'foreignKey' => 'event', 'pick' => 'sponsor', 'section' => 'sponsorLevel', 'subsection' => 'groupLabel', 'sort' => 'sortOrder'];
$definitionFor = fn(string $ctype) => $definition;

echo "Config\n";
$c = LinkedRecordsConfig::fromField($field($full), $definitionFor);
check('section items in declared order', ['premium', 'partner', 'sponsor', 'media', 'supporter'], array_keys($c->sectionItems));
check('section label', 'Medienpartner', $c->sectionItems['media']);
check('collapseOver defaults to 30', 30, $c->collapseOver);
$flat = LinkedRecordsConfig::fromField($field(['ctype' => 'x', 'foreignKey' => 'event', 'title' => 'name']), $definitionFor);
check('no section means no section items', [], $flat->sectionItems);
foreach (['no pick and no title' => ['ctype' => 'x', 'foreignKey' => 'event'], 'no ctype' => ['foreignKey' => 'event', 'pick' => 'a'], 'no foreignKey' => ['ctype' => 'x', 'pick' => 'a']] as $name => $bad) {
    $threw = false;
    try {
        LinkedRecordsConfig::fromField($field($bad), $definitionFor);
    } catch (\yii\base\InvalidConfigException) {
        $threw = true;
    }
    check("fromField throws for $name", true, $threw);
}

const PA = 'parent-A';
const PB = 'parent-B';
$db->createCommand()->batchInsert('picked', ['uuid', 'systitle', 'state'], [
    ['pk1', 'Alpha AG', 2], ['pk2', 'Beta GmbH', 2], ['pk3', 'Gamma SA', 2], ['pk4', 'Alphabet', 1], ['pk5', 'Gone', 0],
    ['pk6', 'Delta AG', 2], ['pk7', 'Epsilon AG', 2],
])->execute();
$ins = fn(string $uuid, string $parent, ?string $pick, ?string $level, ?string $group, int $sort, int $state = 2) => $db->createCommand()->insert('child', [
    'uuid' => $uuid, 'event' => $parent, 'sponsor' => $pick, 'sponsorLevel' => $level, 'groupLabel' => $group, 'sortOrder' => $sort, 'state' => $state, 'created' => 1, 'updated' => 1, 'label' => 'x', 'weight' => 1,
])->execute();
$ins('c1', PA, 'pk1', 'partner', null, 2);
$ins('c2', PA, 'pk2', 'partner', null, 1);
$ins('c3', PA, 'pk3', 'sponsor', 'Mécènes', 1);
$ins('c4', PA, 'pk1', 'sponsor', 'Mécènes', 2, 1);
$ins('c5', PA, 'pk2', 'sponsor', null, 5);
$ins('c6', PA, 'pk3', 'legacy', null, 1);
$ins('cN', PA, 'pk3', null, null, 2);
$ins('cB', PB, 'pk1', 'partner', null, 1);

$svc = new LinkedRecordsService($db, 'child', 'picked');

echo "\nsections\n";
$sections = $svc->sections($c, PA);
check('five configured sections plus uncategorised', ['premium', 'partner', 'sponsor', 'media', 'supporter', null], array_column($sections, 'value'));
check('empty section is still listed', [], $sections[0]['groups']);
check('uncategorised label', 'Ohne Kategorie', $sections[5]['label']);
check('section label from items', 'Partner', $sections[1]['label']);
check('rows ordered by sort', ['c2', 'c1'], array_column($sections[1]['groups'][0]['rows'], 'uuid'));
check('row shape', ['uuid' => 'c2', 'title' => 'Beta GmbH', 'state' => 2, 'sort' => 1], $sections[1]['groups'][0]['rows'][0]);
check('null group first, then the named group', [null, 'Mécènes'], array_column($sections[2]['groups'], 'value'));
check('named group rows', ['c3', 'c4'], array_column($sections[2]['groups'][1]['rows'], 'uuid'));
check('other parent rows excluded', false, in_array('cB', array_merge(...array_map(fn($s) => array_merge(...array_map(fn($g) => array_column($g['rows'], 'uuid'), $s['groups'] ?: [['rows' => []]])), $sections)), true));
check('unknown and NULL section values land in uncategorised', ['c6', 'cN'], array_column($sections[5]['groups'][0]['rows'], 'uuid'));
check('not collapsed below collapseOver', false, $sections[1]['collapsed']);
$flatSvc = $svc->sections(LinkedRecordsConfig::fromField($field(['ctype' => 'x', 'foreignKey' => 'event', 'pick' => 'sponsor', 'sort' => 'sortOrder']), $definitionFor), PA);
check('without section config a single unnamed section', [[null, '']], array_map(fn($s) => [$s['value'], $s['label']], $flatSvc));

echo "\nadd\n";
$new = $svc->add($c, PA, 'sponsor', 'Mécènes', 'pk6');
$row = (new \yii\db\Query())->from('child')->where(['uuid' => $new])->one($db);
check('uuid is a v4 uuid', 1, preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/', $new));
check('new row is online', 2, (int)$row['state']);
check('sort is previous max + 1', 3, (int)$row['sortOrder']);
check('parent, pick, section and group set', [PA, 'pk6', 'sponsor', 'Mécènes'], [$row['event'], $row['sponsor'], $row['sponsorLevel'], $row['groupLabel']]);
check('created and updated are timestamps', true, (int)$row['created'] > 1600000000 && (int)$row['updated'] > 1600000000);
$empty = $svc->add($c, PA, 'media', null, 'pk7');
check('first row of an empty group gets sort 1', 1, (int)(new \yii\db\Query())->select('sortOrder')->from('child')->where(['uuid' => $empty])->scalar($db));

$required = (new \yii\db\Query())->select(['label', 'weight'])->from('child')->where(['uuid' => $empty])->one($db);
check('required columns without default get an empty value of their type', ['', 0], [$required['label'], (int)$required['weight']]);

// Without a pick the row is created empty and filled in its own form: it starts offline,
// so an empty or abandoned entry never shows on a public page.
$titled = LinkedRecordsConfig::fromField($field(['ctype' => 'x', 'foreignKey' => 'event', 'title' => 'label', 'sort' => 'sortOrder']), $definitionFor);
$bare = $svc->add($titled, PA, null, null, null);
check('a new row without a pick starts offline', 1, (int)(new \yii\db\Query())->select('state')->from('child')->where(['uuid' => $bare])->scalar($db));

$before = (int)(new \yii\db\Query())->from('child')->count('*', $db);
$conflict = null;
try {
    $svc->add($c, PA, 'premium', null, 'pk1');
} catch (\yii\web\ConflictHttpException $e) {
    $conflict = $e->getMessage();
}
check('a record already linked to the parent is refused', 'Dieser Eintrag ist schon verknüpft.', $conflict);
check('nothing written by the refused add', $before, (int)(new \yii\db\Query())->from('child')->count('*', $db));
$elsewhere = $svc->add($c, PB, 'partner', null, 'pk2');
check('the same record can be linked to another parent', PB, (new \yii\db\Query())->select('event')->from('child')->where(['uuid' => $elsewhere])->scalar($db));
$db->createCommand()->delete('child', ['uuid' => $elsewhere])->execute();

echo "\nsetState\n";
check('returns the number of changed rows', 2, $svc->setState($c, PA, ['c1', 'c2'], 1));
check('both offline', [1, 1], array_map('intval', (new \yii\db\Query())->select('state')->from('child')->where(['uuid' => ['c1', 'c2']])->orderBy('uuid')->column($db)));
$threw = false;
try {
    $svc->setState($c, PA, ['c1'], 0);
} catch (\yii\base\InvalidArgumentException) {
    $threw = true;
}
check('state other than 1 or 2 is rejected', true, $threw);

echo "\nreorder\n";
$svc->reorder($c, PA, 'premium', null, ['c1', 'c2']);
$rows = (new \yii\db\Query())->select(['uuid', 'sponsorLevel', 'groupLabel', 'sortOrder'])->from('child')->where(['uuid' => ['c1', 'c2']])->orderBy('sortOrder')->all($db);
check('rows moved to premium with sort 1..n', [['c1', 'premium', null, 1], ['c2', 'premium', null, 2]], array_map(fn($r) => [$r['uuid'], $r['sponsorLevel'], $r['groupLabel'], (int)$r['sortOrder']], $rows));

// Groups are ordered by their lowest sort value (CMS and public pages). FBC numbers
// each group in its own block (1000, 3000, 6000 …): a drag must keep the block.
const PR = 'parent-R';
$ins('r1', PR, 'pk1', 'sponsor', 'Avec', 1000);
$ins('r2', PR, 'pk2', 'sponsor', 'Avec', 1001);
$ins('r6', PR, 'pk6', 'sponsor', 'Mécènes', 3000);
$ins('r7', PR, 'pk7', 'sponsor', 'Mécènes', 3001);
$ins('r3', PR, 'pk3', 'sponsor', 'Pauses', 6000);
$ins('r4', PR, 'pk4', 'sponsor', 'Pauses', 6001);
$ins('r5', PR, 'pk5', 'sponsor', 'Pauses', 6002);
$sortsOf = fn(array $uuids) => array_map(fn($u) => (int)(new \yii\db\Query())->select('sortOrder')->from('child')->where(['uuid' => $u])->scalar($db), array_combine($uuids, $uuids));
$groupOrder = fn() => array_column($svc->sections($c, PR)[2]['groups'], 'value');
$svc->reorder($c, PR, 'sponsor', 'Pauses', ['r5', 'r3', 'r4']);
check('a dragged group counts on from its own lowest value', ['r5' => 6000, 'r3' => 6001, 'r4' => 6002], $sortsOf(['r5', 'r3', 'r4']));
check('the dragged group keeps its place among the groups', ['Avec', 'Mécènes', 'Pauses'], $groupOrder());
$svc->reorder($c, PR, 'sponsor', 'Pauses', ['r5', 'r6', 'r3', 'r4']);
check('a row dragged into another group takes that group\'s numbers', ['r5' => 6000, 'r6' => 6001, 'r3' => 6002, 'r4' => 6003], $sortsOf(['r5', 'r6', 'r3', 'r4']));
check('and its group', 'Pauses', (new \yii\db\Query())->select('groupLabel')->from('child')->where(['uuid' => 'r6'])->scalar($db));
check('the group it left stays in place', ['Avec', 'Mécènes', 'Pauses'], $groupOrder());
$svc->reorder($c, PR, 'sponsor', 'Avec', ['r2', 'r1']);
check('the first group stays first', [['r2' => 1000, 'r1' => 1001], ['Avec', 'Mécènes', 'Pauses']], [$sortsOf(['r2', 'r1']), $groupOrder()]);
$svc->reorder($c, PR, 'supporter', null, ['r7']);
check('a row dragged into an empty group keeps its value', ['r7' => 3001], $sortsOf(['r7']));

echo "\nremove\n";
$db->createCommand()->insert('translation', ['uuid' => 't1', 'source_model' => 'eventsponsor', 'source_model_uuid' => 'c3', 'source_model_attribute' => 'x', 'language' => 'en', 'translation' => 'hi'])->execute();
$db->createCommand()->insert('translation', ['uuid' => 't2', 'source_model' => 'eventsponsor', 'source_model_uuid' => 'c5', 'source_model_attribute' => 'x', 'language' => 'en', 'translation' => 'hi'])->execute();
$db->createCommand()->insert('translation_meta', ['source_model' => 'eventsponsor', 'source_model_uuid' => 'c3', 'source_model_attribute' => 'x', 'language' => 'en', 'source_language' => 'de', 'source_hash' => 'a', 'output_hash' => 'b', 'model' => 'm', 'created' => 1])->execute();
check('remove returns true', true, $svc->remove($c, PA, 'c3'));
$count = fn(string $t, string $u) => (int)(new \yii\db\Query())->from($t)->where([$t === 'child' ? 'uuid' : 'source_model_uuid' => $u])->count('*', $db);
check('row deleted', 0, $count('child', 'c3'));
check('translation rows deleted', 0, $count('translation', 'c3'));
check('translation_meta rows deleted', 0, $count('translation_meta', 'c3'));
check('other rows keep their translations', 1, $count('translation', 'c5'));

echo "\ntampered input\n";
foreach (['setState' => fn() => $svc->setState($c, PA, ['cB'], 1), 'reorder' => fn() => $svc->reorder($c, PA, 'premium', null, ['c5', 'cB']), 'remove' => fn() => $svc->remove($c, PA, 'cB')] as $name => $call) {
    $threw = false;
    try {
        $call();
    } catch (\yii\web\ForbiddenHttpException) {
        $threw = true;
    }
    check("$name of a foreign row throws ForbiddenHttpException", true, $threw);
}
$b = (new \yii\db\Query())->from('child')->where(['uuid' => 'cB'])->one($db);
check('foreign row unchanged', [2, 'partner', 1], [(int)$b['state'], $b['sponsorLevel'], (int)$b['sortOrder']]);
check('rows of a rejected reorder untouched', ['sponsor', 5], [(new \yii\db\Query())->select('sponsorLevel')->from('child')->where(['uuid' => 'c5'])->scalar($db), (int)(new \yii\db\Query())->select('sortOrder')->from('child')->where(['uuid' => 'c5'])->scalar($db)]);

echo "\nsortAlphabetically\n";
$alphaAll = LinkedRecordsConfig::fromField($field($full + ['alphaSort' => true]), $definitionFor);
$alphaOne = LinkedRecordsConfig::fromField($field($full + ['alphaSort' => ['supporter']]), $definitionFor);
check('no alphaSort: no section sorts alphabetically', [false, false], [$c->sortsAlphabetically('supporter'), $c->sortsAlphabetically(null)]);
check('alphaSort true: every section', [true, true], [$alphaAll->sortsAlphabetically('supporter'), $alphaAll->sortsAlphabetically('premium')]);
check('alphaSort list: only the listed sections', [true, false, false], [$alphaOne->sortsAlphabetically('supporter'), $alphaOne->sortsAlphabetically('premium'), $alphaOne->sortsAlphabetically(null)]);
const PS = 'parent-S';
$db->createCommand()->batchInsert('picked', ['uuid', 'systitle', 'state'], [['pk8', 'Öko AG', 2], ['pk9', 'Zeta AG', 2], ['pk10', 'aalto oy', 2]])->execute();
$ins('s1', PS, 'pk9', 'supporter', null, 1);
$ins('s2', PS, 'pk8', 'supporter', null, 2, 1);
$ins('s3', PS, 'pk2', 'supporter', null, 3);
$ins('s4', PS, 'pk10', 'supporter', null, 4);
$ins('g1', PS, 'pk7', 'supporter', 'Galerie', 5003);
$ins('g2', PS, 'pk4', 'supporter', 'Galerie', 5007);
$ins('d1', PS, 'pk6', 'supporter', 'Dup', 0);
$ins('d2', PS, 'pk1', 'supporter', 'Dup', 0);
$ins('p1', PS, 'pk3', 'partner', null, 2);
$ins('p2', PS, 'pk1', 'partner', null, 1);
$sortOf = fn(string $u) => (int)(new \yii\db\Query())->select('sortOrder')->from('child')->where(['uuid' => $u])->scalar($db);
$changed = $svc->sortAlphabetically($alphaOne, PS, 'supporter');
check('top group: case-insensitive, umlauts as their letter, offline rows too', ['s4' => 1, 's3' => 2, 's2' => 3, 's1' => 4], ['s4' => $sortOf('s4'), 's3' => $sortOf('s3'), 's2' => $sortOf('s2'), 's1' => $sortOf('s1')]);
check('named group keeps its own sort values (its place among the groups)', ['g2' => 5003, 'g1' => 5007], ['g2' => $sortOf('g2'), 'g1' => $sortOf('g1')]);
check('group with equal sort values gets min..min+n-1', ['d2' => 0, 'd1' => 1], ['d2' => $sortOf('d2'), 'd1' => $sortOf('d1')]);
check('other sections untouched', [2, 1], [$sortOf('p1'), $sortOf('p2')]);
check('returns the rows changed', 7, $changed);
check('groups stay in the same order', [null, 'Dup', 'Galerie'], array_column($svc->sections($alphaOne, PS)[4]['groups'], 'value'));
check('sorting again changes nothing', 0, $svc->sortAlphabetically($alphaOne, PS, 'supporter'));
check('levels and groups unchanged', ['supporter', 'Galerie'], array_values((new \yii\db\Query())->select(['sponsorLevel', 'groupLabel'])->from('child')->where(['uuid' => 'g1'])->one($db)));

echo "\ndefaults\n";
$throwsConfig = function (array $config) use ($field, $definitionFor): bool {
    try {
        LinkedRecordsConfig::fromField($field($config), $definitionFor);
    } catch (\yii\base\InvalidConfigException) {
        return true;
    }

    return false;
};
$rowsOf = fn(string $parent) => array_map(fn($r) => [$r['sponsor'], (int)$r['sortOrder'], (int)$r['state']], (new \yii\db\Query())->select(['sponsor', 'sortOrder', 'state'])->from('child')->where(['event' => $parent])->orderBy('sortOrder')->all($db));
$defaultsCfg = ['ctype' => 'eventsponsor', 'foreignKey' => 'event', 'pick' => 'sponsor', 'sort' => 'sortOrder'];
check('defaultsFrom with section is refused', true, $throwsConfig($full + ['defaultsFrom' => 'DefaultsFixture::picks']));
check('defaultsFrom without pick is refused', true, $throwsConfig(['ctype' => 'x', 'foreignKey' => 'event', 'title' => 'label', 'defaultsFrom' => 'DefaultsFixture::picks']));
check('defaultsFrom that is not callable is refused', true, $throwsConfig($defaultsCfg + ['defaultsFrom' => 'Nope::nothing']));
check('defaultsFrom must be "Class::method", not a global function', true, $throwsConfig($defaultsCfg + ['defaultsFrom' => 'time']));
$boom = LinkedRecordsConfig::fromField($field($defaultsCfg + ['defaultsFrom' => 'DefaultsFixture::boom']), $definitionFor);
check('a defaultsFrom that fails gives no default picks (the form still opens)', [], (function () use ($boom) {
    try {
        return $boom->defaultPicks('x');
    } catch (\Throwable $e) {
        return get_class($e);
    }
})());
$d = LinkedRecordsConfig::fromField($field($defaultsCfg + ['defaultsFrom' => 'DefaultsFixture::picks']), $definitionFor);
check('no defaultsFrom: no default picks', [], LinkedRecordsConfig::fromField($field($defaultsCfg), $definitionFor)->defaultPicks('x'));
check('default texts', ['Solange hier nichts online ist, gilt:', 'Übernehmen und anpassen'], [$d->defaultsNotice, $d->defaultsButton]);
check('own texts', ['N', 'B'], (fn($x) => [$x->defaultsNotice, $x->defaultsButton])(LinkedRecordsConfig::fromField($field($defaultsCfg + ['defaultsFrom' => 'DefaultsFixture::picks', 'defaultsNotice' => 'N', 'defaultsButton' => 'B']), $definitionFor)));
const PD = 'parent-D';
DefaultsFixture::$picks = ['pk2', '', 7, 'pk1', 'pk2'];
check('defaultPicks keeps strings, once, in order', ['pk2', 'pk1'], $d->defaultPicks(PD));
check('pickTitles in input order, unknown dropped', [['uuid' => 'pk2', 'title' => 'Beta GmbH'], ['uuid' => 'pk1', 'title' => 'Alpha AG']], $svc->pickTitles($d, ['pk2', 'missing', 'pk1']));
$ins('dd3', PD, 'pk3', null, null, 4, 1);
check('no online row', false, $svc->hasOnlineRow($d, PD));
check('adopt of nothing changes nothing', ['added' => 0, 'online' => 0], $svc->adopt($d, PD, []));
check('adopt adds the missing, re-enables the linked', ['added' => 2, 'online' => 1], $svc->adopt($d, PD, ['pk2', 'pk3', 'pk1']));
check('order after the existing rows, all online', [['pk3', 4, 2], ['pk2', 5, 2], ['pk1', 6, 2]], $rowsOf(PD));
check('now an online row', true, $svc->hasOnlineRow($d, PD));
check('adopting again changes nothing', ['added' => 0, 'online' => 0], $svc->adopt($d, PD, ['pk2', 'pk3', 'pk1']));
// The website shows only published records: a row online for an unpublished pick does not count
const PE = 'parent-E';
$ins('ee4', PE, 'pk4', null, null, 1);
check('an online row whose pick is unpublished is not an online row', false, $svc->hasOnlineRow($d, PE));
$ins('ee1', PE, 'pk1', null, null, 2);
check('an online row with a published pick is', true, $svc->hasOnlineRow($d, PE));
// Only records that exist are linked: defaultsFrom is project code, not trusted input
const PF = 'parent-F';
check('adopt skips uuids that are not pickable records', ['added' => 1, 'online' => 0], $svc->adopt($d, PF, ['missing', 'pk1']));
check('only the existing record is linked', [['pk1', 1, 2]], $rowsOf(PF));
check('adopted rows are v4 uuids with timestamps', true, (fn($r) => preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-4/', $r['uuid']) === 1 && (int)$r['created'] > 1600000000)((new \yii\db\Query())->from('child')->where(['event' => PD, 'sponsor' => 'pk1'])->one($db)));

echo "\nsearch\n";
check('search by systitle, state <> 0, ordered', [['uuid' => 'pk1', 'title' => 'Alpha AG'], ['uuid' => 'pk4', 'title' => 'Alphabet']], $svc->search($c, 'parent-C', 'Alph'));
check('search honours the limit', 1, count($svc->search($c, 'parent-C', 'a', 1)));
check('records already linked to the parent are not offered', [['uuid' => 'pk4', 'title' => 'Alphabet']], $svc->search($c, PA, 'Alph'));
check('records linked to another parent are still offered', [['uuid' => 'pk2', 'title' => 'Beta GmbH']], $svc->search($c, PB, 'Beta'));
// A row without a pick (NULL) must not empty the result: NOT IN with a NULL matches nothing
$ins('cX', PB, null, 'partner', null, 9);
check('a row without a pick does not hide every record', [['uuid' => 'pk2', 'title' => 'Beta GmbH']], $svc->search($c, PB, 'Beta'));

shortLinkDone();
