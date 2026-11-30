<?php

namespace giantbits\crelish\components\DeepClone;

use yii\base\InvalidConfigException;
use yii\db\Connection;
use yii\db\Query;
use yii\db\TableSchema;

/**
 * Copies a record together with the records that point at it.
 *
 * Configured per element by its `clone` block. Everything copied starts as a
 * draft (state 1: not public) with a new uuid. Plain queries against the given
 * connection; table names come from the injected callable.
 */
class DeepClone
{
    private const STATE_DRAFT = 1;

    /** @var array<string,?TableSchema> schemas read in the current run, by table */
    private array $schemas = [];

    /** @var callable(string):string */
    private $tableFor;

    public function __construct(private readonly Connection $db, callable $tableFor)
    {
        $this->tableFor = $tableFor;
    }

    /**
     * @param array<string,mixed> $input values collected by the clone dialog
     * @throws InvalidConfigException when the element is not cloneable or a callable is missing
     * @throws \Throwable anything raised while copying, after a full rollback
     */
    public function run(string $ctype, object $cloneConfig, string $sourceUuid, array $input = []): DeepCloneResult
    {
        if (empty($cloneConfig->deep)) {
            throw new InvalidConfigException("Element '$ctype' does not allow a deep clone.");
        }
        $hook = $this->callable($cloneConfig->hook ?? null, 'hook');
        if (!empty($cloneConfig->defaults)) {
            $this->callable($cloneConfig->defaults, 'defaults');
        }

        $table = ($this->tableFor)($ctype);
        $source = (new Query())->from($table)->where(['uuid' => $sourceUuid])->one($this->db);
        if ($source === false) {
            throw new \InvalidArgumentException("Record '$sourceUuid' not found in '$table'.");
        }

        // Read fresh once per clone, not once per copied row
        $this->schemas = [];
        $result = new DeepCloneResult();
        $transaction = $this->db->beginTransaction();
        try {
            $copy = $this->copyRow($table, $source, []);
            $result->newUuid = $copy['uuid'];
            $this->copyTranslations($sourceUuid, $copy['uuid']);

            foreach ($cloneConfig->children ?? [] as $child) {
                $childTable = ($this->tableFor)($child->ctype);
                $rows = (new Query())->from($childTable)->where([$child->foreignKey => $sourceUuid])->all($this->db);
                foreach ($rows as $row) {
                    $childCopy = $this->copyRow($childTable, $row, [$child->foreignKey => $copy['uuid']]);
                    $this->copyTranslations($row['uuid'], $childCopy['uuid']);
                }
                $result->counts[$child->ctype] = ($result->counts[$child->ctype] ?? 0) + count($rows);
            }

            foreach ($cloneConfig->junctions ?? [] as $junction) {
                $result->counts[$junction->table] = ($result->counts[$junction->table] ?? 0)
                    + $this->copyJunction($junction->table, $junction->foreignKey, $sourceUuid, $copy['uuid']);
            }

            if ($hook !== null) {
                $hook($source, $copy, $input, $result);
            }
            $transaction->commit();
        } catch (\Throwable $e) {
            $transaction->rollBack();
            throw $e;
        }

        return $result;
    }

    /**
     * @return array<string,mixed> proposed form values, empty without a defaults callable
     */
    public function defaults(object $cloneConfig, array $sourceRow): array
    {
        $defaults = $this->callable($cloneConfig->defaults ?? null, 'defaults');

        return $defaults === null ? [] : (array)$defaults($sourceRow);
    }

    private function callable(?string $spec, string $what): ?callable
    {
        if ($spec === null || $spec === '') {
            return null;
        }
        $callable = explode('::', $spec, 2);
        if (count($callable) !== 2 || !is_callable($callable)) {
            throw new InvalidConfigException("Clone $what '$spec' is not callable.");
        }

        return $callable;
    }

    /**
     * Inserts a draft copy of a row with a new uuid and returns the copy.
     *
     * @param array<string,mixed> $overrides
     * @return array<string,mixed>
     */
    private function copyRow(string $table, array $row, array $overrides): array
    {
        $columns = $this->schema($table)?->columnNames ?? array_keys($row);
        $now = time();
        $copy = array_merge($row, $overrides, ['uuid' => $this->uuid()]);
        if (in_array('state', $columns, true)) {
            $copy['state'] = self::STATE_DRAFT;
        }
        foreach (['created', 'updated'] as $column) {
            if (in_array($column, $columns, true)) {
                $copy[$column] = $now;
            }
        }
        $this->insert($table, $copy);

        return $copy;
    }

    private function copyJunction(string $table, string $foreignKey, string $sourceUuid, string $newUuid): int
    {
        $schema = $this->schema($table);
        if (!$schema instanceof TableSchema) {
            throw new InvalidConfigException("Clone junction table '$table' does not exist.");
        }
        $rows = (new Query())->from($table)->where([$foreignKey => $sourceUuid])->all($this->db);
        foreach ($rows as $row) {
            $row[$foreignKey] = $newUuid;
            foreach (['id', 'uuid'] as $key) {
                if (!in_array($key, $schema->primaryKey, true)) {
                    continue;
                }
                $column = $schema->getColumn($key);
                if ($column->autoIncrement) {
                    unset($row[$key]);
                } else {
                    $row[$key] = $this->uuid();
                }
            }
            $this->insert($table, $row);
        }

        return count($rows);
    }

    private function copyTranslations(string $oldUuid, string $newUuid): void
    {
        if ($this->schema('translation') !== null) {
            $rows = (new Query())->from('translation')->where(['source_model_uuid' => $oldUuid])->all($this->db);
            foreach ($rows as $row) {
                $row['uuid'] = $this->uuid();
                $row['source_model_uuid'] = $newUuid;
                $this->insert('translation', $row);
            }
        }
        if ($this->schema('translation_meta') !== null) {
            $rows = (new Query())->from('translation_meta')->where(['source_model_uuid' => $oldUuid])->all($this->db);
            foreach ($rows as $row) {
                unset($row['id']);
                $row['source_model_uuid'] = $newUuid;
                $this->insert('translation_meta', $row);
            }
        }
    }

    private function schema(string $table): ?TableSchema
    {
        if (!array_key_exists($table, $this->schemas)) {
            $this->schemas[$table] = $this->db->getTableSchema($table, true);
        }

        return $this->schemas[$table];
    }

    /**
     * Plain INSERT with bound values. Command::insert() typecasts through the
     * column schema, which encodes JSON columns a second time (values read
     * from the source are already JSON text); a copy must be byte-identical.
     *
     * @param array<string,mixed> $row
     */
    private function insert(string $table, array $row): void
    {
        $columns = [];
        $params = [];
        foreach (array_values($row) as $i => $value) {
            $params[":p$i"] = $value;
        }
        foreach (array_keys($row) as $column) {
            $columns[] = $this->db->quoteColumnName($column);
        }
        $sql = 'INSERT INTO ' . $this->db->quoteTableName($table)
            . ' (' . implode(', ', $columns) . ') VALUES (' . implode(', ', array_keys($params)) . ')';
        $this->db->createCommand($sql, $params)->execute();
    }

    private function uuid(): string
    {
        $data = random_bytes(16);
        $data[6] = chr(ord($data[6]) & 0x0f | 0x40);
        $data[8] = chr(ord($data[8]) & 0x3f | 0x80);

        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($data), 4));
    }
}
