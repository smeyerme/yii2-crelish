<?php

namespace giantbits\crelish\components\LinkedRecords;

use Yii;
use yii\base\InvalidArgumentException;
use yii\db\Connection;
use yii\db\Query;
use yii\web\ConflictHttpException;
use yii\web\ForbiddenHttpException;

/**
 * Reads and changes the child records that point at a parent record.
 *
 * Plain queries, no ActiveRecord: the child table is addressed by name and the
 * columns come from the field's LinkedRecordsConfig.
 */
class LinkedRecordsService
{
    public function __construct(
        private readonly Connection $db,
        private readonly string $childTable,
        private readonly ?string $pickTable,
    ) {
    }

    /**
     * @return list<array{value:?string,label:string,collapsed:bool,groups:list<array{value:?string,rows:list<array{uuid:string,title:string,state:int,sort:int}>}>}>
     */
    public function sections(LinkedRecordsConfig $c, string $parentUuid): array
    {
        $rows = $this->rows($c, $parentUuid);

        if ($c->section === null) {
            return [$this->buildSection(null, '', $rows, $c)];
        }

        $bySection = [];
        $uncategorised = [];
        foreach ($rows as $row) {
            if ($row['section'] !== null && array_key_exists($row['section'], $c->sectionItems)) {
                $bySection[$row['section']][] = $row;
            } else {
                $uncategorised[] = $row;
            }
        }

        $sections = [];
        foreach ($c->sectionItems as $value => $label) {
            $sections[] = $this->buildSection((string)$value, $label, $bySection[$value] ?? [], $c);
        }
        if ($uncategorised !== []) {
            $sections[] = $this->buildSection(null, Yii::t('crelish', 'Ohne Kategorie'), $uncategorised, $c);
        }

        return $sections;
    }

    /**
     * A picked record is linked online. Without a pick the row is created empty, to be
     * filled in its own form, and starts offline (1): an empty or abandoned entry must
     * never show on a public page.
     *
     * @return string uuid of the new child record
     * @throws ConflictHttpException when the picked record is already linked to the parent
     */
    public function add(LinkedRecordsConfig $c, string $parentUuid, ?string $section, ?string $subsection, ?string $pickUuid): string
    {
        $picked = $c->pick !== null && $pickUuid !== null;
        if ($picked && (new Query())->from($this->childTable)->where([$c->foreignKey => $parentUuid, $c->pick => $pickUuid])->exists($this->db)) {
            throw new ConflictHttpException(self::alreadyLinkedMessage());
        }

        $row = $this->newRow($c, $parentUuid, $pickUuid, $picked ? 2 : 1, $this->maxSort($c, $parentUuid, $section, $subsection) + 1, $section, $subsection, time());
        $this->db->createCommand()->insert($this->childTable, $row)->execute();

        return $row['uuid'];
    }

    /**
     * Whether any row of the parent is online (2). With a pick, the picked record must be
     * published (2) too, when its table has a state: a public page shows only those.
     */
    public function hasOnlineRow(LinkedRecordsConfig $c, string $parentUuid): bool
    {
        $query = (new Query())->from(['c' => $this->childTable])->where(['c.' . $c->foreignKey => $parentUuid, 'c.state' => 2]);
        if ($c->pick !== null && $this->pickTable !== null && isset($this->db->getTableSchema($this->pickTable)?->columns['state'])) {
            $query->innerJoin(['p' => $this->pickTable], 'p.uuid = c.' . $this->db->quoteColumnName($c->pick))->andWhere(['p.state' => 2]);
        }

        return $query->exists($this->db);
    }

    /**
     * Titles of pickable records, in the order given; unknown uuids are dropped.
     *
     * @param list<string> $pickUuids
     * @return list<array{uuid:string,title:string}>
     */
    public function pickTitles(LinkedRecordsConfig $c, array $pickUuids): array
    {
        if ($this->pickTable === null || $c->pick === null || $pickUuids === []) {
            return [];
        }

        $titles = (new Query())->select(['systitle', 'uuid'])->from($this->pickTable)->where(['uuid' => array_values($pickUuids)])->indexBy('uuid')->column($this->db);
        $result = [];
        foreach ($pickUuids as $uuid) {
            if (array_key_exists($uuid, $titles)) {
                $result[] = ['uuid' => $uuid, 'title' => (string)$titles[$uuid]];
            }
        }

        return $result;
    }

    /**
     * Links the picks online: those not yet linked are added after the existing
     * rows (in the given order), those linked offline are put online. Uuids that
     * are no pickable record are skipped. Running it again changes nothing.
     *
     * @param list<string> $pickUuids
     * @return array{added:int,online:int}
     */
    public function adopt(LinkedRecordsConfig $c, string $parentUuid, array $pickUuids): array
    {
        $result = ['added' => 0, 'online' => 0];
        if ($c->pick === null || $pickUuids === []) {
            return $result;
        }

        $pickUuids = array_values(array_unique($pickUuids));
        if ($this->pickTable !== null) {
            $existing = (new Query())->select('uuid')->from($this->pickTable)->where(['uuid' => $pickUuids])->column($this->db);
            $pickUuids = array_values(array_filter($pickUuids, fn(string $uuid) => in_array($uuid, $existing, true)));
        }
        if ($pickUuids === []) {
            return $result;
        }

        $transaction = $this->db->beginTransaction();
        try {
            $linked = (new Query())->select(['state', $c->pick])->from($this->childTable)->where([$c->foreignKey => $parentUuid, $c->pick => $pickUuids])->indexBy($c->pick)->column($this->db);
            $sort = $this->maxSort($c, $parentUuid, null, null);
            $now = time();
            foreach ($pickUuids as $pick) {
                if (!array_key_exists($pick, $linked)) {
                    $this->db->createCommand()->insert($this->childTable, $this->newRow($c, $parentUuid, $pick, 2, ++$sort, null, null, $now))->execute();
                    $result['added']++;
                } elseif ((int)$linked[$pick] !== 2) {
                    $result['online'] += $this->db->createCommand()->update($this->childTable, ['state' => 2, 'updated' => $now], [$c->foreignKey => $parentUuid, $c->pick => $pick])->execute() > 0 ? 1 : 0;
                }
            }
            $transaction->commit();
        } catch (\Throwable $e) {
            $transaction->rollBack();
            throw $e;
        }

        return $result;
    }

    /**
     * @param list<string> $childUuids
     * @return int rows changed
     */
    public function setState(LinkedRecordsConfig $c, string $parentUuid, array $childUuids, int $state): int
    {
        if ($state !== 1 && $state !== 2) {
            throw new InvalidArgumentException('State must be 1 (offline) or 2 (online).');
        }
        $this->assertOwned($c, $parentUuid, $childUuids);

        return $this->db->createCommand()
            ->update($this->childTable, ['state' => $state, 'updated' => time()], ['uuid' => $childUuids, $c->foreignKey => $parentUuid])
            ->execute();
    }

    /**
     * Writes the section/subsection and a running sort value onto every listed row.
     *
     * Groups are ordered by their lowest sort value, so the count starts at the
     * lowest value the group already had (rows dragged in from elsewhere left
     * out): a group numbered in its own block (FBC: 1000, 3000, 6000 …) keeps
     * its place. A group that had no rows yet starts at the lowest value of
     * the rows dragged in; a parent without values starts at 1.
     *
     * @param list<string> $orderedUuids
     */
    public function reorder(LinkedRecordsConfig $c, string $parentUuid, ?string $section, ?string $subsection, array $orderedUuids): void
    {
        $this->assertOwned($c, $parentUuid, $orderedUuids);

        $transaction = $this->db->beginTransaction();
        try {
            $start = $this->groupStart($c, $parentUuid, $section, $subsection, $orderedUuids);
            $now = time();
            foreach (array_values($orderedUuids) as $i => $uuid) {
                $values = [$c->sort => $start + $i, 'updated' => $now];
                if ($c->section !== null) {
                    $values[$c->section] = $this->emptyToNull($section);
                }
                if ($c->subsection !== null) {
                    $values[$c->subsection] = $this->emptyToNull($subsection);
                }
                $this->db->createCommand()->update($this->childTable, $values, ['uuid' => $uuid, $c->foreignKey => $parentUuid])->execute();
            }
            $transaction->commit();
        } catch (\Throwable $e) {
            $transaction->rollBack();
            throw $e;
        }
    }

    /**
     * Sorts every group of one section by title, A to Z (the page language's
     * collation: case and accents do not split the order). Each group keeps the
     * sort values it had, so its place among the groups stays; a group whose
     * values repeat gets its lowest value counting up. Manual drag-sort stays possible.
     *
     * @return int rows whose sort changed
     */
    public function sortAlphabetically(LinkedRecordsConfig $c, string $parentUuid, ?string $section): int
    {
        $section = $this->emptyToNull($section);
        $groups = [];
        foreach ($this->rows($c, $parentUuid) as $row) {
            if ($c->section === null || $row['section'] === $section) {
                $groups[$row['subsection'] ?? ''][] = $row;
            }
        }

        $compare = self::titleComparator();
        $changes = [];
        foreach ($groups as $rows) {
            $sorts = array_column($rows, 'sort');
            sort($sorts);
            if (count(array_unique($sorts)) !== count($sorts)) {
                $sorts = range($sorts[0], $sorts[0] + count($sorts) - 1);
            }
            usort($rows, fn(array $a, array $b) => $compare($a['title'], $b['title']) ?: strcmp($a['uuid'], $b['uuid']));
            foreach ($rows as $i => $row) {
                if ($row['sort'] !== $sorts[$i]) {
                    $changes[$row['uuid']] = $sorts[$i];
                }
            }
        }
        if ($changes === []) {
            return 0;
        }

        $transaction = $this->db->beginTransaction();
        try {
            $now = time();
            foreach ($changes as $uuid => $sort) {
                $this->db->createCommand()->update($this->childTable, [$c->sort => $sort, 'updated' => $now], ['uuid' => $uuid, $c->foreignKey => $parentUuid])->execute();
            }
            $transaction->commit();
        } catch (\Throwable $e) {
            $transaction->rollBack();
            throw $e;
        }

        return count($changes);
    }

    /**
     * Title order for sortAlphabetically(): untitled rows last.
     *
     * @return callable(string, string): int
     */
    private static function titleComparator(): callable
    {
        $collator = class_exists(\Collator::class) ? new \Collator((string)(Yii::$app->language ?: 'de')) : null;

        return static function (string $a, string $b) use ($collator): int {
            if ($a === '' || $b === '') {
                return ($a === '') <=> ($b === '');
            }

            return $collator !== null ? (int)$collator->compare($a, $b) : strnatcasecmp($a, $b);
        };
    }

    /**
     * Deletes the child record together with its translation rows.
     */
    public function remove(LinkedRecordsConfig $c, string $parentUuid, string $childUuid): bool
    {
        $this->assertOwned($c, $parentUuid, [$childUuid]);

        $transaction = $this->db->beginTransaction();
        try {
            $this->db->createCommand()->delete('translation', ['source_model_uuid' => $childUuid])->execute();
            $this->db->createCommand()->delete('translation_meta', ['source_model_uuid' => $childUuid])->execute();
            $deleted = $this->db->createCommand()->delete($this->childTable, ['uuid' => $childUuid, $c->foreignKey => $parentUuid])->execute();
            $transaction->commit();
        } catch (\Throwable $e) {
            $transaction->rollBack();
            throw $e;
        }

        return $deleted > 0;
    }

    /**
     * The editor's message for a record that is already linked to the parent.
     */
    public static function alreadyLinkedMessage(): string
    {
        return Yii::t('crelish', 'Dieser Eintrag ist schon verknüpft.');
    }

    /**
     * Records that can be picked for the parent: matching title, not offline (0),
     * and not linked to this parent already.
     *
     * @return list<array{uuid:string,title:string}>
     */
    public function search(LinkedRecordsConfig $c, string $parentUuid, string $q, int $limit = 20): array
    {
        if ($this->pickTable === null || $c->pick === null) {
            return [];
        }

        // IS NOT NULL: one NULL in a NOT IN list makes the condition match nothing
        $linked = (new Query())
            ->select($c->pick)
            ->from($this->childTable)
            ->where([$c->foreignKey => $parentUuid])
            ->andWhere(['not', [$c->pick => null]]);

        $rows = (new Query())
            ->select(['uuid', 'systitle'])
            ->from($this->pickTable)
            ->where(['<>', 'state', 0])
            ->andWhere(['like', 'systitle', $q])
            ->andWhere(['not in', 'uuid', $linked])
            ->orderBy(['systitle' => SORT_ASC])
            ->limit($limit)
            ->all($this->db);

        return array_map(fn(array $r) => ['uuid' => (string)$r['uuid'], 'title' => (string)$r['systitle']], $rows);
    }

    /**
     * @return list<array{uuid:string,title:string,state:int,sort:int,section:?string,subsection:?string}>
     */
    private function rows(LinkedRecordsConfig $c, string $parentUuid): array
    {
        $columns = ['uuid', 'state', $c->sort];
        foreach ([$c->pick, $c->title, $c->section, $c->subsection] as $column) {
            if ($column !== null) {
                $columns[] = $column;
            }
        }
        $records = (new Query())->select(array_unique($columns))->from($this->childTable)->where([$c->foreignKey => $parentUuid])->all($this->db);

        $pickTitles = [];
        if ($c->title === null && $c->pick !== null && $this->pickTable !== null && $records !== []) {
            $pickTitles = (new Query())
                ->select(['systitle', 'uuid'])
                ->from($this->pickTable)
                ->where(['uuid' => array_values(array_unique(array_filter(array_column($records, $c->pick))))])
                ->indexBy('uuid')
                ->column($this->db);
        }

        $rows = [];
        foreach ($records as $r) {
            $title = $c->title !== null ? $r[$c->title] : ($pickTitles[$r[$c->pick]] ?? '');
            $rows[] = [
                'uuid' => (string)$r['uuid'],
                'title' => (string)$title,
                'state' => (int)$r['state'],
                'sort' => (int)$r[$c->sort],
                'section' => $c->section !== null ? $this->emptyToNull($r[$c->section]) : null,
                'subsection' => $c->subsection !== null ? $this->emptyToNull($r[$c->subsection]) : null,
            ];
        }

        usort($rows, fn($a, $b) => [$a['sort'], $a['title']] <=> [$b['sort'], $b['title']]);

        return $rows;
    }

    /**
     * @param list<array> $rows already ordered by sort, title
     */
    private function buildSection(?string $value, string $label, array $rows, LinkedRecordsConfig $c): array
    {
        $groups = [];
        foreach ($rows as $row) {
            $groups[$row['subsection'] ?? ''][] = ['uuid' => $row['uuid'], 'title' => $row['title'], 'state' => $row['state'], 'sort' => $row['sort']];
        }

        // Rows arrive ordered by sort, so insertion order is the order of each group's lowest sort.
        $ordered = [];
        if (isset($groups[''])) {
            $ordered[] = ['value' => null, 'rows' => $groups['']];
            unset($groups['']);
        }
        foreach ($groups as $groupValue => $groupRows) {
            $ordered[] = ['value' => (string)$groupValue, 'rows' => $groupRows];
        }

        return [
            'value' => $value,
            'label' => $label,
            'collapsed' => count($rows) > $c->collapseOver,
            'groups' => $ordered,
        ];
    }

    /**
     * First sort value for reorder(): the lowest value among the listed rows that
     * are already in the group, else among all listed rows, else 1.
     *
     * @param list<string> $uuids
     */
    private function groupStart(LinkedRecordsConfig $c, string $parentUuid, ?string $section, ?string $subsection, array $uuids): int
    {
        $listed = (new Query())->from($this->childTable)->where([$c->foreignKey => $parentUuid, 'uuid' => $uuids]);
        $inGroup = clone $listed;
        if ($c->section !== null) {
            $inGroup->andWhere($this->nullableCondition($c->section, $section));
        }
        if ($c->subsection !== null) {
            $inGroup->andWhere($this->nullableCondition($c->subsection, $subsection));
        }

        $start = $inGroup->min($c->sort, $this->db) ?? $listed->min($c->sort, $this->db);

        return $start === null ? 1 : (int)$start;
    }

    private function maxSort(LinkedRecordsConfig $c, string $parentUuid, ?string $section, ?string $subsection): int
    {
        $query = (new Query())->from($this->childTable)->where([$c->foreignKey => $parentUuid]);
        if ($c->section !== null) {
            $query->andWhere($this->nullableCondition($c->section, $section));
        }
        if ($c->subsection !== null) {
            $query->andWhere($this->nullableCondition($c->subsection, $subsection));
        }

        return (int)$query->max($c->sort, $this->db);
    }

    private function nullableCondition(string $column, ?string $value): array
    {
        $value = $this->emptyToNull($value);

        return $value === null ? ['or', [$column => null], [$column => '']] : [$column => $value];
    }

    /**
     * Empty values for NOT NULL columns without a default, so a row can be created
     * before its form is filled in (strict-mode databases reject the bare insert).
     * `+` is a union, so columns add() sets itself keep their values.
     *
     * @return array<string,string|int>
     */
    private function requiredDefaults(): array
    {
        $schema = $this->db->getTableSchema($this->childTable, true);
        $defaults = [];
        foreach ($schema?->columns ?? [] as $column) {
            if ($column->allowNull || $column->defaultValue !== null || $column->autoIncrement) {
                continue;
            }
            $defaults[$column->name] = in_array($column->phpType, ['integer', 'double', 'boolean'], true) ? 0 : '';
        }

        return $defaults;
    }

    /**
     * @param list<string> $childUuids
     * @throws ForbiddenHttpException when any uuid is not a child of the parent
     */
    private function assertOwned(LinkedRecordsConfig $c, string $parentUuid, array $childUuids): void
    {
        $childUuids = array_values(array_unique($childUuids));
        if ($childUuids === []) {
            return;
        }

        $owned = (int)(new Query())->from($this->childTable)->where(['uuid' => $childUuids, $c->foreignKey => $parentUuid])->count('*', $this->db);
        if ($owned !== count($childUuids)) {
            throw new ForbiddenHttpException('Record does not belong to this parent.');
        }
    }

    /**
     * A new child row of the parent, with the columns the table requires.
     *
     * @return array<string,mixed> (uuid included)
     */
    private function newRow(LinkedRecordsConfig $c, string $parentUuid, ?string $pickUuid, int $state, int $sort, ?string $section, ?string $subsection, int $now): array
    {
        $row = [
            'uuid' => $this->uuid(),
            $c->foreignKey => $parentUuid,
            'state' => $state,
            $c->sort => $sort,
            'created' => $now,
            'updated' => $now,
        ];
        if ($c->pick !== null) {
            $row[$c->pick] = $pickUuid;
        }
        if ($c->section !== null) {
            $row[$c->section] = $this->emptyToNull($section);
        }
        if ($c->subsection !== null) {
            $row[$c->subsection] = $this->emptyToNull($subsection);
        }

        return $row + $this->requiredDefaults();
    }

        private function emptyToNull(mixed $value): ?string
    {
        return $value === null || $value === '' ? null : (string)$value;
    }

    /**
     * v4 uuid, the same shape CrelishDynamicModel::GUIDv4() produces for new records.
     */
    private function uuid(): string
    {
        $data = random_bytes(16);
        $data[6] = chr(ord($data[6]) & 0x0f | 0x40);
        $data[8] = chr(ord($data[8]) & 0x3f | 0x80);

        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($data), 4));
    }
}
