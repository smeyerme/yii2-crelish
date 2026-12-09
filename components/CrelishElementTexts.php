<?php

namespace giantbits\crelish\components;

use Yii;

/**
 * Texts of element definitions in the CMS language.
 *
 * Element definitions (workspace/elements/*.json) carry their interface texts
 * verbatim: element and tab names, group headings, field labels, help texts,
 * placeholders, dropdown choices and the titles inside jsonEditor schemas. This
 * shows them in the given language from the project's own catalog,
 * messages/<lang>/elements.php (source text => translation). A text without an
 * entry, an empty entry, or a language without a catalog shows as written.
 *
 * The catalog is a plain PHP file, not a Yii message category: nothing registers
 * or machine-translates missing texts at runtime, and a project without catalogs
 * logs nothing.
 */
class CrelishElementTexts
{
  /** Keys whose string value is interface text. */
  private const TEXT_KEYS = ['label', 'labelSingular', 'helpText', 'placeholder', 'hint', 'description', 'title', 'addLabel', 'createLabel', 'defaultsNotice', 'defaultsButton'];

  /** Keys holding data or validation, never interface text: not descended into. */
  private const SKIP_KEYS = ['default', 'defaults', 'examples', 'enum', 'const', 'rules'];

  /** Types of JSON schema nodes; any other `type` is a Crelish field type. */
  private const SCHEMA_TYPES = ['object', 'array', 'string', 'number', 'integer', 'boolean', 'null'];

  /** @var array<string, array<string, string>> catalogs by file path */
  private static array $catalogs = [];

  /**
   * The definition with its texts in $language (default: the application language).
   * Returns a copy; the definition passed in is left unchanged.
   */
  public static function translate(object|array $definition, ?string $language = null): object|array
  {
    $catalog = self::catalog($language);
    if ($catalog === []) {
      return $definition;
    }

    return self::walk($definition, static function (string $text) use ($catalog): string {
      $translation = $catalog[$text] ?? null;
      return is_string($translation) && $translation !== '' ? $translation : $text;
    });
  }

  /** One text in $language (default: the application language). */
  public static function text(string $text, ?string $language = null): string
  {
    $translation = self::catalog($language)[$text] ?? null;

    return is_string($translation) && $translation !== '' ? $translation : $text;
  }

  /**
   * Every interface text of the definition, each once, in order of appearance:
   * what a catalog has to cover.
   *
   * @return string[]
   */
  public static function collect(object|array $definition): array
  {
    $texts = [];
    self::walk($definition, static function (string $text) use (&$texts): string {
      if (trim($text) !== '') {
        $texts[$text] = true;
      }
      return $text;
    });

    return array_keys($texts);
  }

  /** Forget loaded catalogs (tests, or after a catalog was rewritten). */
  public static function reset(): void
  {
    self::$catalogs = [];
  }

  /**
   * @return array<string, string>
   */
  private static function catalog(?string $language): array
  {
    $language = strtolower((string)($language ?? Yii::$app->language));
    if ($language === '') {
      return [];
    }
    $base = Yii::getAlias('@app/messages', false);
    if ($base === false) {
      return [];
    }

    $candidates = [$language];
    $primary = preg_split('/[-_]/', $language)[0];
    if ($primary !== $language) {
      $candidates[] = $primary;
    }

    foreach ($candidates as $candidate) {
      $file = $base . DIRECTORY_SEPARATOR . $candidate . DIRECTORY_SEPARATOR . 'elements.php';
      if (!array_key_exists($file, self::$catalogs)) {
        $messages = is_file($file) ? require $file : [];
        self::$catalogs[$file] = is_array($messages) ? $messages : [];
      }
      if (self::$catalogs[$file] !== []) {
        return self::$catalogs[$file];
      }
    }

    return [];
  }

  /**
   * Copy of $node with $text applied to every interface text.
   */
  private static function walk(mixed $node, callable $text): mixed
  {
    if (is_object($node)) {
      $copy = new \stdClass();
      foreach (get_object_vars($node) as $k => $value) {
        $copy->{$k} = self::child((string)$k, $value, $node, $text);
      }
      return $copy;
    }

    if (is_array($node)) {
      $copy = [];
      foreach ($node as $k => $value) {
        $copy[$k] = self::child((string)$k, $value, $node, $text);
      }
      return $copy;
    }

    return $node;
  }

  private static function child(string $key, mixed $value, object|array $parent, callable $text): mixed
  {
    if (is_string($value)) {
      return in_array($key, self::TEXT_KEYS, true) ? $text($value) : $value;
    }
    if (in_array($key, self::SKIP_KEYS, true)) {
      return $value;
    }
    if ($key === 'enum_titles' && is_array($value)) {
      return array_map(static fn($t) => is_string($t) ? $text($t) : $t, $value);
    }
    if ($key === 'items' && self::isField($parent) && (is_array($value) || is_object($value))) {
      // Choices of a dropdown, radio or checkbox list: value => text.
      $choices = is_object($value) ? get_object_vars($value) : $value;
      $mapped = array_map(static fn($t) => is_string($t) ? $text($t) : $t, $choices);
      return is_object($value) ? (object)$mapped : $mapped;
    }

    return self::walk($value, $text);
  }

  /** A Crelish field (as opposed to a JSON schema node): its type is not a schema type. */
  private static function isField(object|array $node): bool
  {
    $type = is_object($node) ? ($node->type ?? null) : ($node['type'] ?? null);

    return is_string($type) && !in_array($type, self::SCHEMA_TYPES, true);
  }
}
