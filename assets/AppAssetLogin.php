<?php
/**
 * @link http://www.yiiframework.com/
 * @copyright Copyright (c) 2008 Yii Software LLC
 * @license http://www.yiiframework.com/license/
 */

namespace app\assets;

use yii\web\AssetBundle;


/**
 * @author Qiang Xue <qiang.xue@gmail.com>
 * @since 2.0
 */
class AppAssetLogin extends AssetBundle
{
    public $basePath = '@webroot';
    public $baseUrl = '@web';
    public $css = [
        'css/login/style-main.css',
        'css/login/branded-login.css?v=20261216-3',
    ];
    public $js = [
         //  'js/jquery.min.js',
          // 'js/matrix.login.js'
    ];
    public $depends = [
       // 'yii\web\YiiAsset',
      'yii\bootstrap\BootstrapAsset',
    ];
}
