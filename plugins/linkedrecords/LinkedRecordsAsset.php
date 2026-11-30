<?php

namespace giantbits\crelish\plugins\linkedrecords;

use yii\web\AssetBundle;
use yii\web\YiiAsset;

/**
 * Script and styles of the linkedRecords panel. Plain JS, no build step.
 *
 * No jsOptions position: the field registers this bundle before the CMS layout
 * registers CrelishAsset, which pins YiiAsset to the head. A position here would
 * be handed down to YiiAsset first and then clash with the layout ("higher
 * javascript file position"). The script needs no position of its own: it only
 * attaches delegated listeners to `document`, which works from the head as well.
 */
class LinkedRecordsAsset extends AssetBundle
{
  public $sourcePath = __DIR__ . '/assets';
  public $css = ['linkedrecords.css'];
  public $js = ['linkedrecords.js'];
  public $publishOptions = ['forceCopy' => YII_DEBUG];
  public $depends = [YiiAsset::class];
}
