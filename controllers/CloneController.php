<?php

namespace giantbits\crelish\controllers;

use giantbits\crelish\components\CrelishAccess;
use giantbits\crelish\components\CrelishBaseController;
use giantbits\crelish\components\CrelishDynamicModel;
use giantbits\crelish\components\CrelishModelResolver;
use giantbits\crelish\components\DeepClone\DeepClone;
use giantbits\crelish\components\ElementTitleResolver;
use Yii;
use yii\db\Query;
use yii\filters\AccessControl;
use yii\filters\VerbFilter;
use yii\helpers\Html;
use yii\web\NotFoundHttpException;

/**
 * Dialog for deep clones: elements with a `clone.deep` block copy a record
 * together with the records that belong to it (see DeepClone).
 */
class CloneController extends CrelishBaseController
{
  public $layout = 'crelish.twig';

  public function behaviors(): array
  {
    return array_merge(parent::behaviors(), [
      'access' => [
        'class' => AccessControl::class,
        'rules' => [CrelishAccess::editorRule()],
      ],
      'verbs' => [
        'class' => VerbFilter::class,
        'actions' => ['form' => ['GET'], 'run' => ['POST']],
      ],
    ]);
  }

  public function actionForm(string $ctype = '', string $uuid = ''): string
  {
    [$config, $source] = $this->load($ctype, $uuid);
    $defaults = $this->deepClone()->defaults($config, $source);

    $inputs = [];
    foreach ($config->inputs ?? [] as $input) {
      $key = (string)($input->key ?? '');
      if ($key === '') {
        continue;
      }
      $inputs[] = [
        'key' => $key,
        'label' => (string)($input->label ?? $key),
        'type' => ($input->type ?? 'text') === 'date' ? 'date' : 'text',
        'value' => (string)($defaults[$key] ?? ''),
      ];
    }

    $this->view->title = Yii::t('crelish', 'Kopie erstellen (Entwurf)');

    return $this->render('form.twig', [
      'ctype' => $ctype,
      'uuid' => $uuid,
      'title' => ElementTitleResolver::resolve($uuid, $ctype) ?: (string)($source['systitle'] ?? $source['title'] ?? $source['name'] ?? $uuid),
      'inputs' => $inputs,
      'csrfParam' => Yii::$app->request->csrfParam,
      'csrfToken' => Yii::$app->request->csrfToken,
      'runUrl' => Yii::$app->urlManager->createUrl(['/' . $this->module->id . '/clone/run', 'ctype' => $ctype, 'uuid' => $uuid]),
      'backUrl' => Yii::$app->urlManager->createUrl(['/' . $this->module->id . '/content/update', 'ctype' => $ctype, 'uuid' => $uuid]),
    ]);
  }

  public function actionRun(string $ctype = '', string $uuid = '')
  {
    [$config] = $this->load($ctype, $uuid);

    // Only the inputs the element declares reach the hook
    $posted = (array)Yii::$app->request->post('input', []);
    $input = [];
    foreach ($config->inputs ?? [] as $declared) {
      $key = (string)($declared->key ?? '');
      if ($key !== '' && isset($posted[$key]) && is_scalar($posted[$key])) {
        $input[$key] = (string)$posted[$key];
      }
    }

    try {
      $result = $this->deepClone()->run($ctype, $config, $uuid, $input);
    } catch (\Throwable $e) {
      if ($e instanceof \yii\db\Exception) {
        // SQL and table details are for the log, not for the editor
        Yii::error('Deep clone of ' . $ctype . ' ' . $uuid . ' failed: ' . $e->getMessage(), __METHOD__);
        $message = Yii::t('crelish', 'Die Kopie konnte nicht erstellt werden (Datenbankfehler).');
      } else {
        $message = Html::encode($e->getMessage());
      }
      // The alert body is HTML
      Yii::$app->session->setFlash('error', $message);

      return $this->redirect(['/' . $this->module->id . '/clone/form', 'ctype' => $ctype, 'uuid' => $uuid]);
    }

    // What was copied along with the record, named as the editors know it
    $labels = $this->copiedLabels($config);
    $counts = [];
    foreach ($result->counts as $name => $count) {
      $counts[] = ($labels[$name] ?? $name) . ' ' . $count;
    }
    // A list: FlashMessages keeps it until it is closed
    $messages = [$counts === []
      ? Yii::t('crelish', 'Kopie erstellt (Entwurf).')
      : Yii::t('crelish', 'Kopie erstellt (Entwurf): {counts}', ['counts' => implode(', ', $counts)])];
    foreach ($result->messages as $message) {
      $messages[] = $message;
    }
    Yii::$app->session->setFlash('success', $messages);

    return $this->redirect(['/' . $this->module->id . '/content/update', 'ctype' => $ctype, 'uuid' => $result->newUuid]);
  }

  /**
   * Labels of what a clone copies: a child's `label` in the clone block, else the
   * label of its element definition; a junction's `label` in the clone block.
   * Anything without one keeps its name.
   *
   * @return array<string,string> ctype or junction table => label
   */
  private function copiedLabels(object $config): array
  {
    $labels = [];
    foreach ($config->children ?? [] as $child) {
      $ctype = (string)($child->ctype ?? '');
      if ($ctype === '') {
        continue;
      }
      $label = $child->label ?? null;
      if (empty($label) && preg_match('/^[A-Za-z0-9_]+$/', $ctype)) {
        $definition = CrelishDynamicModel::loadElementDefinition($ctype);
        $label = $definition->label ?? $definition->labelSingular ?? null;
      }
      if (!empty($label)) {
        $labels[$ctype] = (string)$label;
      }
    }
    foreach ($config->junctions ?? [] as $junction) {
      if (!empty($junction->table) && !empty($junction->label)) {
        $labels[(string)$junction->table] = (string)$junction->label;
      }
    }

    return $labels;
  }

  protected function deepClone(): DeepClone
  {
    return new DeepClone(Yii::$app->db, static fn(string $ctype): string => CrelishModelResolver::getModelClass($ctype)::tableName());
  }

  /**
   * The element's clone block and the source row.
   *
   * @return array{0: object, 1: array<string,mixed>}
   * @throws NotFoundHttpException unknown element, no deep clone configured, or no such record
   */
  private function load(string $ctype, string $uuid): array
  {
    // The ctype names a file in workspace/elements
    if (!preg_match('/^[A-Za-z0-9_]+$/', $ctype) || $uuid === '') {
      throw new NotFoundHttpException();
    }
    $definition = CrelishDynamicModel::loadElementDefinition($ctype);
    $config = $definition->clone ?? null;
    if (!is_object($config) || empty($config->deep)) {
      throw new NotFoundHttpException();
    }

    $table = CrelishModelResolver::getModelClass($ctype)::tableName();
    $source = (new Query())->from($table)->where(['uuid' => $uuid])->one(Yii::$app->db);
    if ($source === false) {
      throw new NotFoundHttpException();
    }

    return [$config, $source];
  }
}
