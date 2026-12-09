<?php

namespace giantbits\crelish\components\LinkedRecords;

use Yii;
use yii\base\InvalidConfigException;

/**
 * Settings of one `linkedRecords` element field: which child records point at
 * the record being edited, and how they are grouped and ordered.
 */
final class LinkedRecordsConfig
{
    /**
     * @param array<string,string> $sectionItems value => label, in declared order
     * @param bool|list<string> $alphaSort sections with an A-Z button: true for all, or their values
     */
    private function __construct(
        public readonly string $ctype,
        public readonly string $foreignKey,
        public readonly ?string $pick,
        public readonly ?string $title,
        public readonly ?string $section,
        public readonly ?string $subsection,
        public readonly string $sort,
        public readonly int $collapseOver,
        public readonly array $sectionItems,
        public readonly bool|array $alphaSort = false,
        public readonly ?string $defaultsFrom = null,
        public readonly string $defaultsNotice = '',
        public readonly string $defaultsButton = '',
    ) {
    }

    /**
     * @param object $field element field definition carrying a `config` object
     * @param callable $definitionFor fn(string $ctype): object, the element definition of the child ctype
     * @throws InvalidConfigException
     */
    public static function fromField(object $field, callable $definitionFor): self
    {
        $config = (array)($field->config ?? []);
        $key = $field->key ?? '?';

        $ctype = self::string($config['ctype'] ?? null);
        $foreignKey = self::string($config['foreignKey'] ?? null);
        if ($ctype === null || $foreignKey === null) {
            throw new InvalidConfigException("linkedRecords field '$key' needs config.ctype and config.foreignKey.");
        }

        $pick = self::string($config['pick'] ?? null);
        $title = self::string($config['title'] ?? null);
        if ($pick === null && $title === null) {
            throw new InvalidConfigException("linkedRecords field '$key' needs config.pick or config.title.");
        }

        $section = self::string($config['section'] ?? null);

        $defaultsFrom = self::string($config['defaultsFrom'] ?? null);
        if ($defaultsFrom !== null) {
            if ($pick === null || $section !== null) {
                throw new InvalidConfigException("linkedRecords field '$key': config.defaultsFrom needs config.pick and no config.section.");
            }
            // A static method only: a bare function name would let an element file call any global function
            if (!str_contains($defaultsFrom, '::') || !is_callable($defaultsFrom)) {
                throw new InvalidConfigException("linkedRecords field '$key': config.defaultsFrom '$defaultsFrom' is not a callable \"Class::method\".");
            }
        }

        return new self(
            $ctype,
            $foreignKey,
            $pick,
            $title,
            $section,
            self::string($config['subsection'] ?? null),
            self::string($config['sort'] ?? null) ?? 'sort',
            isset($config['collapseOver']) ? (int)$config['collapseOver'] : 30,
            $section === null ? [] : self::sectionItems($definitionFor($ctype), $section),
            self::alphaSort($config['alphaSort'] ?? null),
            $defaultsFrom,
            self::string($config['defaultsNotice'] ?? null) ?? Yii::t('crelish', 'Solange hier nichts online ist, gilt:'),
            self::string($config['defaultsButton'] ?? null) ?? Yii::t('crelish', 'Übernehmen und anpassen'),
        );
    }

    /**
     * Records that apply while the list has no online row (config `defaultsFrom`,
     * "Class::method", called with the parent uuid): non-empty strings only,
     * each once, in the order returned. A method that fails is logged and gives
     * no picks: the parent's form must still open.
     *
     * @return list<string>
     */
    public function defaultPicks(string $parentUuid): array
    {
        if ($this->defaultsFrom === null) {
            return [];
        }

        try {
            $returned = (array)call_user_func($this->defaultsFrom, $parentUuid);
        } catch (\Throwable $e) {
            Yii::error("linkedRecords defaultsFrom '{$this->defaultsFrom}' failed for '$parentUuid': " . $e->getMessage(), __METHOD__);

            return [];
        }

        $picks = [];
        foreach ($returned as $pick) {
            if (is_string($pick) && $pick !== '' && !in_array($pick, $picks, true)) {
                $picks[] = $pick;
            }
        }

        return $picks;
    }

    /**
     * Whether a section offers the A-Z button (config `alphaSort`: true for every
     * section, or a list of section values). With sections configured, the
     * uncategorised rows (section null) never do.
     */
    public function sortsAlphabetically(?string $section): bool
    {
        if ($this->section !== null && $section === null) {
            return false;
        }
        if ($this->alphaSort === true) {
            return true;
        }

        return is_array($this->alphaSort) && $section !== null && in_array($section, $this->alphaSort, true);
    }

    /**
     * @return bool|list<string>
     */
    private static function alphaSort(mixed $value): bool|array
    {
        if ($value === true) {
            return true;
        }
        if (is_array($value)) {
            return array_values(array_map('strval', array_filter($value, 'is_scalar')));
        }

        return false;
    }

    private static function string(mixed $value): ?string
    {
        return is_string($value) && $value !== '' ? $value : null;
    }

    /**
     * @return array<string,string>
     */
    private static function sectionItems(object $definition, string $sectionKey): array
    {
        foreach ($definition->fields ?? [] as $definitionField) {
            if (($definitionField->key ?? null) === $sectionKey) {
                $items = [];
                foreach ((array)($definitionField->items ?? []) as $value => $label) {
                    $items[(string)$value] = (string)$label;
                }

                return $items;
            }
        }

        return [];
    }
}
