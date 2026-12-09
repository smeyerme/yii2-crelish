<?php

namespace giantbits\crelish\plugins\linkedrecords;

use giantbits\crelish\components\CrelishDynamicModel;
use giantbits\crelish\components\CrelishElementTexts;
use giantbits\crelish\components\CrelishFormWidget;
use giantbits\crelish\components\CrelishModelResolver;
use giantbits\crelish\components\LinkedRecords\LinkedRecordsConfig;
use giantbits\crelish\components\LinkedRecords\LinkedRecordsService;
use Yii;
use yii\base\InvalidArgumentException;
use yii\base\InvalidConfigException;
use yii\helpers\Url;

/**
 * Field type `linkedRecords`: the child records that point at the record being
 * edited, in sections and groups, with online/offline switches, drag-sort, add
 * and remove. Virtual: nothing is stored on the parent; every change goes
 * straight to the child table through LinkedRecordsController.
 *
 * Element JSON:
 *   {"key": "sponsors", "label": "Sponsoren", "type": "linkedRecords", "virtual": true,
 *    "config": {"ctype": "eventsponsor", "foreignKey": "event", "pick": "sponsor",
 *               "section": "sponsorLevel", "subsection": "groupLabel", "sort": "sortOrder",
 *               "collapseOver": 30, "addLabel": "+ Sponsor", "alphaSort": ["supporter"]}}
 *
 * `defaultsFrom` ("Class::method", called with the parent uuid, returning uuids of
 * pickable records; needs `pick`, no `section`): while no row is online, the panel
 * lists those records read-only (`defaultsNotice`) with a button (`defaultsButton`)
 * that links them online after the existing rows.
 *
 * `alphaSort` (true for every section, or a list of section values) adds an A-Z
 * button to those sections: one click sorts their groups by title, which drag-sort
 * can then change again.
 *
 * Edit, "+" without pick and "Neuen … anlegen" (with pick) open the child's or
 * the picked type's form in a side panel (overlay mode); `createLabel` sets the
 * create link's text where "Neuen <labelSingular> anlegen" is wrong German
 * ("+ Neues Hotel anlegen").
 */
class LinkedRecords extends CrelishFormWidget
{
  public $data;
  public $formKey;
  public $field;

  public function run(): string
  {
    LinkedRecordsAsset::register($this->getView());

    $parentCtype = (string)($this->model->ctype ?? '');
    $parentUuid = !empty($this->model->uuid) ? (string)$this->model->uuid : null;

    if ($parentUuid === null) {
      return self::renderPanel($parentCtype, $this->field, null);
    }

    // A misconfigured field must not take the whole edit form down with it
    try {
      $config = self::configFor($this->field);
      $service = self::serviceFor($config);
    } catch (InvalidConfigException|InvalidArgumentException $e) {
      return self::renderPanel($parentCtype, $this->field, $parentUuid, null, null, $e->getMessage());
    }

    return self::renderPanel($parentCtype, $this->field, $parentUuid, $config, $service);
  }

  /**
   * The panel markup. Without a parent uuid only the "save first" note.
   */
  public static function renderPanel(
    string $parentCtype,
    object $field,
    ?string $parentUuid,
    ?LinkedRecordsConfig $config = null,
    ?LinkedRecordsService $service = null,
    ?string $error = null,
  ): string {
    $addLabel = $field->config->addLabel ?? null;
    $createLabel = $field->config->createLabel ?? null;
    $createUrl = $config !== null && $error === null ? self::createUrl($config) : null;

    $sections = [];
    $defaults = null;
    if ($parentUuid !== null && $config !== null && $service !== null && $error === null) {
      $sections = self::viewSections($config, $service->sections($config, $parentUuid));
      $defaults = self::defaults($config, $service, $parentUuid);
    }

    return Yii::$app->getView()->renderFile(__DIR__ . '/views/panel.twig', [
      'label' => (string)($field->label ?? ''),
      'parentCtype' => $parentCtype,
      'fieldKey' => (string)($field->key ?? ''),
      'parent' => $parentUuid,
      'error' => $error,
      'sections' => $sections,
      'defaults' => $defaults,
      'hasPick' => $config?->pick !== null,
      'hasSubsection' => $config?->subsection !== null,
      'addLabel' => is_string($addLabel) && $addLabel !== '' ? CrelishElementTexts::text($addLabel) : Yii::t('crelish', '+ Eintrag'),
      'createUrl' => $createUrl,
      'createLabel' => match (true) {
        $createUrl === null => null,
        is_string($createLabel) && $createLabel !== '' => CrelishElementTexts::text($createLabel),
        default => '+ ' . self::createLabel($config),
      },
      'urls' => [
        'panel' => Url::to(['/crelish/linked-records/panel']),
        'search' => Url::to(['/crelish/linked-records/search']),
        'add' => Url::to(['/crelish/linked-records/add']),
        'state' => Url::to(['/crelish/linked-records/state']),
        'reorder' => Url::to(['/crelish/linked-records/reorder']),
        'sort' => Url::to(['/crelish/linked-records/sort']),
        'remove' => Url::to(['/crelish/linked-records/remove']),
        'adopt' => Url::to(['/crelish/linked-records/adopt']),
      ],
    ]);
  }

  /**
   * The read-only defaults block (config `defaultsFrom`): what applies while the
   * list has no online row. Null when it has one, or when there are no defaults.
   *
   * @return array{notice:string,button:string,items:list<string>}|null
   */
  private static function defaults(LinkedRecordsConfig $config, LinkedRecordsService $service, string $parentUuid): ?array
  {
    if ($config->defaultsFrom === null || $service->hasOnlineRow($config, $parentUuid)) {
      return null;
    }

    $items = array_column($service->pickTitles($config, $config->defaultPicks($parentUuid)), 'title');
    if ($items === []) {
      return null;
    }

    // The field's own texts in the editor's language (project catalog messages/<lang>/elements.php)
    return [
      'notice' => CrelishElementTexts::text($config->defaultsNotice),
      'button' => CrelishElementTexts::text($config->defaultsButton),
      'items' => $items,
    ];
  }

  /**
   * @throws InvalidConfigException
   */
  public static function configFor(object $field): LinkedRecordsConfig
  {
    $config = LinkedRecordsConfig::fromField($field, static fn(string $ctype): object => self::definition($ctype));
    // Fail on a child element that does not exist, also when no section needs its definition
    self::definition($config->ctype);

    return $config;
  }

  /**
   * @throws InvalidConfigException|InvalidArgumentException when a table cannot be resolved
   */
  public static function serviceFor(LinkedRecordsConfig $config): LinkedRecordsService
  {
    return new LinkedRecordsService(
      Yii::$app->db,
      self::table($config->ctype),
      $config->pick !== null ? self::pickTable($config) : null,
    );
  }

  /**
   * Table of the records the `pick` field of the child links to (its relationSelect ctype).
   *
   * @throws InvalidConfigException|InvalidArgumentException
   */
  public static function pickTable(LinkedRecordsConfig $config): string
  {
    return self::table(self::pickCtype($config));
  }

  /**
   * Element the `pick` field of the child links to (its relationSelect ctype).
   *
   * @throws InvalidConfigException
   */
  private static function pickCtype(LinkedRecordsConfig $config): string
  {
    $pickField = null;
    foreach (self::definition($config->ctype)->fields ?? [] as $field) {
      if (($field->key ?? null) === $config->pick) {
        $pickField = $field;
        break;
      }
    }

    $pickCtype = $pickField->config->ctype ?? null;
    if (!is_string($pickCtype) || !self::isCtype($pickCtype)) {
      throw new InvalidConfigException("linkedRecords: the field '{$config->pick}' of '{$config->ctype}' needs config.ctype.");
    }

    return $pickCtype;
  }

  /**
   * Child form in overlay mode, for the side panel.
   */
  public static function editUrl(LinkedRecordsConfig $config, string $uuid): string
  {
    return Url::to(['/crelish/content/update', 'ctype' => $config->ctype, 'uuid' => $uuid, 'overlay' => 1]);
  }

  /**
   * Create form of the picked type in overlay mode; null without pick.
   *
   * @throws InvalidConfigException
   */
  public static function createUrl(LinkedRecordsConfig $config): ?string
  {
    if ($config->pick === null) {
      return null;
    }

    return Url::to(['/crelish/content/create', 'ctype' => self::pickCtype($config), 'overlay' => 1]);
  }

  /**
   * "Neuen <labelSingular of the picked element> anlegen" (its label as fallback); null without pick.
   *
   * @throws InvalidConfigException
   */
  public static function createLabel(LinkedRecordsConfig $config): ?string
  {
    if ($config->pick === null) {
      return null;
    }

    $definition = self::definition(self::pickCtype($config));
    foreach (['labelSingular', 'label'] as $key) {
      $label = $definition->{$key} ?? null;
      if (is_string($label) && trim($label) !== '') {
        return Yii::t('crelish', 'Neuen {label} anlegen', ['label' => trim($label)]);
      }
    }

    return Yii::t('crelish', 'Neuen Eintrag anlegen');
  }

  /**
   * Element names end up in file paths; only plain names are accepted.
   */
  public static function isCtype(string $ctype): bool
  {
    return preg_match('/^[A-Za-z0-9_]+$/', $ctype) === 1;
  }

  /**
   * @throws InvalidConfigException
   */
  private static function definition(string $ctype): object
  {
    $definition = self::isCtype($ctype) ? CrelishDynamicModel::loadElementDefinition($ctype) : null;
    if ($definition === null) {
      throw new InvalidConfigException("linkedRecords: unknown element '$ctype'.");
    }

    return $definition;
  }

  /**
   * @throws InvalidArgumentException when no model exists for the ctype
   */
  private static function table(string $ctype): string
  {
    return CrelishModelResolver::getModelClass($ctype)::tableName();
  }

  /**
   * Adds what the template needs: row count, a top group (also when empty, so
   * rows can be dragged out of a named group) and the edit link per row.
   */
  private static function viewSections(LinkedRecordsConfig $config, array $sections): array
  {
    foreach ($sections as &$section) {
      if ($section['groups'] === [] || $section['groups'][0]['value'] !== null) {
        array_unshift($section['groups'], ['value' => null, 'rows' => []]);
      }

      $section['alphaSort'] = $config->sortsAlphabetically($section['value']);
      $section['count'] = 0;
      foreach ($section['groups'] as &$group) {
        $section['count'] += count($group['rows']);
        foreach ($group['rows'] as &$row) {
          $row['online'] = $row['state'] === 2;
          $row['editUrl'] = self::editUrl($config, $row['uuid']);
        }
        unset($row);
      }
      unset($group);
    }
    unset($section);

    return $sections;
  }
}
