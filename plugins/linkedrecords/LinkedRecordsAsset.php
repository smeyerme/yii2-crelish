<?php

namespace giantbits\crelish\plugins\linkedrecords;

use yii\web\AssetBundle;
use yii\web\View;
use yii\web\YiiAsset;

/**
 * Script and styles of the linkedRecords panel. Plain JS, no build step.
 */
class LinkedRecordsAsset extends AssetBundle
{
  public $sourcePath = __DIR__ . '/assets';
  public $css = ['linkedrecords.css'];
  public $js = ['linkedrecords.js'];
  public $jsOptions = ['position' => View::POS_END];
  public $publishOptions = ['forceCopy' => YII_DEBUG];
  public $depends = [YiiAsset::class];
}
