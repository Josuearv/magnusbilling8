<?php

// change the following paths if necessary
$yii    = dirname(__FILE__) . '/yii/framework/yii.php';
$config = dirname(__FILE__) . '/protected/config/main.php';

defined('YII_DEBUG') or define('YII_DEBUG', true);
// specify how many levels of call stack should be shown in each log message
defined('YII_TRACE_LEVEL') or define('YII_TRACE_LEVEL', 3);

// The panel is addressed by path (index.php/<controller>/<action>). Yii would also let an "r"
// query parameter replace that route after the path has been used for the CSRF and permission
// checks, so the parameter is dropped.
unset($_GET['r']);

require_once $yii;
Yii::createWebApplication($config)->run();
