<?php

namespace giantbits\crelish\components\LinkedRecords;

use yii\base\InvalidConfigException;

/**
 * Settings of one `linkedRecords` element field: which child records point at
 * the record being edited, and how they are grouped and ordered.
 */
final class LinkedRecordsConfig
{
    /**
     * @param array<string,string> $sectionItems value => label, in declared order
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
        );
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
