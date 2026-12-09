<?php

namespace giantbits\crelish\controllers;

use giantbits\crelish\components\CrelishAccess;
use giantbits\crelish\components\CrelishDynamicModel;
use giantbits\crelish\components\CrelishModelResolver;
use giantbits\crelish\components\LinkedRecords\LinkedRecordsConfig;
use giantbits\crelish\components\LinkedRecords\LinkedRecordsService;
use giantbits\crelish\plugins\linkedrecords\LinkedRecords;
use Yii;
use yii\base\InvalidArgumentException;
use yii\base\InvalidConfigException;
use yii\db\IntegrityException;
use yii\db\Query;
use yii\filters\AccessControl;
use yii\filters\VerbFilter;
use yii\web\BadRequestHttpException;
use yii\web\ConflictHttpException;
use yii\web\Controller;
use yii\web\Response;

/**
 * Endpoints of the `linkedRecords` field: the panel, search and the changes
 * the panel makes to the child records of one parent.
 *
 * Every request names the parent element (`parentCtype`), the field (`field`)
 * and the parent record (`parent`). Which table is written and through which
 * column the rows belong to the parent comes from that field's definition
 * only, never from the request.
 */
class LinkedRecordsController extends Controller
{
  /** Longest group name accepted for a new sub-section */
  private const MAX_GROUP_LENGTH = 255;

  public function behaviors(): array
  {
    return [
      'access' => [
        'class' => AccessControl::class,
        // Admin only (login + admin role), like every CrelishBaseController
        'rules' => [CrelishAccess::editorRule()],
      ],
      'verbs' => [
        'class' => VerbFilter::class,
        'actions' => [
          'panel' => ['GET'],
          'search' => ['GET'],
          'add' => ['POST'],
          'state' => ['POST'],
          'reorder' => ['POST'],
          'sort' => ['POST'],
          'remove' => ['POST'],
          'adopt' => ['POST'],
        ],
      ],
    ];
  }

  public function beforeAction($action): bool
  {
    Yii::$app->response->format = Response::FORMAT_JSON;

    return parent::beforeAction($action);
  }

  /**
   * The panel markup, fetched again after every change.
   */
  public function actionPanel(): string
  {
    [$config, $service, $parent, $field, $parentCtype] = $this->context();

    Yii::$app->response->format = Response::FORMAT_HTML;

    return LinkedRecords::renderPanel($parentCtype, $field, $parent, $config, $service);
  }

  /**
   * @return list<array{uuid:string,title:string}>
   */
  public function actionSearch(): array
  {
    [$config, $service, $parent] = $this->context();

    return $service->search($config, $parent, trim($this->stringParam('q')));
  }

  /**
   * @return array{uuid:string,editUrl:string}
   */
  public function actionAdd(): array
  {
    [$config, $service, $parent] = $this->context();

    $section = $this->section($config);
    $subsection = $this->subsection();

    $pick = null;
    if ($config->pick !== null) {
      $pick = $this->stringParam('pick');
      if ($pick === '' || !(new Query())->from($this->pickTable($config))->where(['uuid' => $pick])->exists(Yii::$app->db)) {
        throw new BadRequestHttpException('Unknown record to link.');
      }
    }

    try {
      $uuid = $service->add($config, $parent, $section, $subsection, $pick);
    } catch (IntegrityException $e) {
      // A unique index the service's own check did not see coming (two editors at once)
      throw new ConflictHttpException(LinkedRecordsService::alreadyLinkedMessage(), 0, $e);
    }

    return ['uuid' => $uuid, 'editUrl' => LinkedRecords::editUrl($config, $uuid)];
  }

  /**
   * @return array{changed:int}
   */
  public function actionState(): array
  {
    [$config, $service, $parent] = $this->context();

    $state = $this->stringParam('state');
    if ($state !== '1' && $state !== '2') {
      throw new BadRequestHttpException('State must be 1 (offline) or 2 (online).');
    }

    return ['changed' => $service->setState($config, $parent, $this->uuidsParam(), (int)$state)];
  }

  /**
   * @return array{ok:true}
   */
  public function actionReorder(): array
  {
    [$config, $service, $parent] = $this->context();

    $service->reorder($config, $parent, $this->section($config), $this->subsection(), $this->uuidsParam());

    return ['ok' => true];
  }

  /**
   * The A-Z button: sorts a section's groups by title (config `alphaSort`).
   *
   * @return array{changed:int}
   */
  public function actionSort(): array
  {
    [$config, $service, $parent] = $this->context();

    $section = $this->section($config);
    if (!$config->sortsAlphabetically($section)) {
      throw new BadRequestHttpException('This section is not sorted alphabetically.');
    }

    return ['changed' => $service->sortAlphabetically($config, $parent, $section)];
  }

  /**
   * The defaults button: links the field's defaultsFrom records online.
   *
   * @return array{added:int,online:int}
   */
  public function actionAdopt(): array
  {
    [$config, $service, $parent] = $this->context();

    if ($config->defaultsFrom === null) {
      throw new BadRequestHttpException('This field has no defaults.');
    }

    try {
      return $service->adopt($config, $parent, $config->defaultPicks($parent));
    } catch (IntegrityException $e) {
      // Two clicks at once: the unique index refused the second insert
      throw new ConflictHttpException(LinkedRecordsService::alreadyLinkedMessage(), 0, $e);
    }
  }

  /**
   * @return array{removed:bool}
   */
  public function actionRemove(): array
  {
    [$config, $service, $parent] = $this->context();

    $uuid = $this->stringParam('uuid');
    if ($uuid === '') {
      throw new BadRequestHttpException('Missing uuid.');
    }

    return ['removed' => $service->remove($config, $parent, $uuid)];
  }

  /**
   * The config of a `linkedRecords` field of a parent element.
   *
   * @throws BadRequestHttpException when the element or field does not exist,
   *   the field is of another type or its config is incomplete
   */
  public function resolveConfig(string $parentCtype, string $fieldKey): LinkedRecordsConfig
  {
    return $this->configOf($this->field($parentCtype, $fieldKey));
  }

  /**
   * @throws BadRequestHttpException
   */
  private function configOf(object $field): LinkedRecordsConfig
  {
    try {
      return LinkedRecords::configFor($field);
    } catch (InvalidConfigException $e) {
      throw new BadRequestHttpException($e->getMessage(), 0, $e);
    }
  }

  /**
   * @return object the field definition
   * @throws BadRequestHttpException
   */
  private function field(string $parentCtype, string $fieldKey): object
  {
    // The ctype becomes part of a file path in loadElementDefinition()
    if (!LinkedRecords::isCtype($parentCtype)) {
      throw new BadRequestHttpException('Unknown element.');
    }

    $definition = CrelishDynamicModel::loadElementDefinition($parentCtype);
    if ($definition === null) {
      throw new BadRequestHttpException('Unknown element.');
    }

    foreach ($definition->fields ?? [] as $field) {
      if (($field->key ?? null) === $fieldKey) {
        if (($field->type ?? null) !== 'linkedRecords') {
          throw new BadRequestHttpException('Not a linkedRecords field.');
        }

        return $field;
      }
    }

    throw new BadRequestHttpException('Unknown field.');
  }

  /**
   * Config, service, parent uuid, field definition and parent ctype of this request.
   *
   * @return array{0:LinkedRecordsConfig,1:LinkedRecordsService,2:string,3:object,4:string}
   * @throws BadRequestHttpException
   */
  private function context(): array
  {
    $parentCtype = $this->stringParam('parentCtype');
    $field = $this->field($parentCtype, $this->stringParam('field'));
    $config = $this->configOf($field);

    try {
      $service = LinkedRecords::serviceFor($config);
      $parentTable = CrelishModelResolver::getModelClass($parentCtype)::tableName();
    } catch (InvalidConfigException|InvalidArgumentException $e) {
      throw new BadRequestHttpException($e->getMessage(), 0, $e);
    }

    $parent = $this->stringParam('parent');
    if ($parent === '' || !(new Query())->from($parentTable)->where(['uuid' => $parent])->exists(Yii::$app->db)) {
      throw new BadRequestHttpException('Unknown parent record.');
    }

    return [$config, $service, $parent, $field, $parentCtype];
  }

  private function pickTable(LinkedRecordsConfig $config): string
  {
    try {
      return LinkedRecords::pickTable($config);
    } catch (InvalidConfigException|InvalidArgumentException $e) {
      throw new BadRequestHttpException($e->getMessage(), 0, $e);
    }
  }

  /**
   * The target section: one of the configured section values, or none.
   */
  private function section(LinkedRecordsConfig $config): ?string
  {
    $section = $this->stringParam('section');
    if ($section === '' || $config->section === null) {
      return null;
    }
    if (!array_key_exists($section, $config->sectionItems)) {
      throw new BadRequestHttpException('Unknown section.');
    }

    return $section;
  }

  /**
   * The target group: free text (a new group exists once a row carries it).
   */
  private function subsection(): ?string
  {
    $subsection = trim($this->stringParam('subsection'));
    if (mb_strlen($subsection) > self::MAX_GROUP_LENGTH) {
      throw new BadRequestHttpException('Group name too long.');
    }

    return $subsection === '' ? null : $subsection;
  }

  /**
   * @return list<string>
   */
  private function uuidsParam(): array
  {
    $uuids = $this->param('uuids');
    if (!is_array($uuids) || $uuids === []) {
      throw new BadRequestHttpException('uuids must be a non-empty list.');
    }
    foreach ($uuids as $uuid) {
      if (!is_string($uuid) || $uuid === '') {
        throw new BadRequestHttpException('uuids must be a list of strings.');
      }
    }

    return array_values($uuids);
  }

  private function stringParam(string $name): string
  {
    $value = $this->param($name);
    if ($value === null) {
      return '';
    }
    if (!is_string($value)) {
      throw new BadRequestHttpException("$name must be a string.");
    }

    return $value;
  }

  private function param(string $name): mixed
  {
    $request = Yii::$app->getRequest();

    return $request->getIsPost() ? $request->getBodyParam($name) : $request->getQueryParam($name);
  }
}
