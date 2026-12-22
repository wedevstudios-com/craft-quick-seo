<?php

/**
 * PHPStan bootstrap for the Craft 6 analysis: registers the Yii 2 adapter's class aliases (as the adapter
 * does at runtime), so legacy class names resolve to their Craft 6 classes.
 */

$craft6 = getenv('QS_CRAFT6_ROOT') ?: dirname(__DIR__, 4) . '/craft6';

require_once $craft6 . '/vendor/yiisoft/yii2/Yii.php';
require_once $craft6 . '/vendor/craftcms/yii2-adapter/legacy/Craft.php';
(new CraftCms\Yii2Adapter\ClassAliases())->register();
