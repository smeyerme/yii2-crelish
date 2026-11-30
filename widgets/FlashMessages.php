<?php
namespace giantbits\crelish\widgets;

use kartik\widgets\AlertBlock;
use yii\web\View;
use yii\base\Widget;
use yii\helpers\Html;

class FlashMessages extends Widget
{
  /**
   * [$messages description]
   * @var [type]
   */
  private $messages;

  /**
   * [init description]
   * @return [type] [description]
   */
  public function init()
  {
    $this->messages = \Yii::$app->session->getAllFlashes();
    $this->buildClientScript();
    parent::init();
  }

  /**
   * [buildClientScript description]
   * @return [type] [description]
   */
  private function buildClientScript()
  {
    $cs = '//nothing';

    \Yii::$app->view->registerJs($cs, View::POS_END, 'crelish-messages');
  }

  /**
   * Milliseconds until the alerts fade; 0 keeps them until closed.
   *
   * A flash set as a list (several lines, e.g. the result of a deep clone)
   * carries more than can be read in a moment: it stays.
   *
   * @param array<string,mixed> $flashes
   */
  public static function delayFor(array $flashes): int
  {
    foreach ($flashes as $message) {
      if (is_array($message)) {
        return 0;
      }
    }

    return 2500;
  }

  /**
  * [run description]
  * @return [type] [description]
  */
  public function run()
  {
    if(sizeof($this->messages) === 0) {
      return;
    }

    ;

    echo AlertBlock::widget([
      'useSessionFlash' => true,
      'type' => AlertBlock::TYPE_ALERT,
      'delay' => self::delayFor($this->messages),
    ]);

    foreach ($this->messages as $key => $message) {
    }
  }
}
