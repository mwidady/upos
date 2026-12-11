<?php

use yii\helpers\Html;
use app\components\AppGridView as GridView;
use yii\widgets\Pjax;
/* @var $this yii\web\View */
/* @var $searchModel app\models\ItemsSearch */
/* @var $dataProvider yii\data\ActiveDataProvider */

$this->title = 'Items';
$this->params['breadcrumbs'][] = $this->title;
?>
<div class="container-fluid">
    <?php // echo $this->render('_search', ['model' => $searchModel]); ?>

    <p>
        <?= Html::a('Create', ['create'], ['class' => 'btn btn-primary']) ?>
        &nbsp;
         <?= Html::a('Upload Items', ['upload'], ['class' => 'btn btn-info']) ?>
    </p>
<?php Pjax::begin(); ?>    <?= GridView::widget([
        'dataProvider' => $dataProvider,
        'filterModel' => $searchModel,
        'columns' => [
            ['class' => 'yii\grid\SerialColumn'],

            [
                'label' => 'Image',
                'format' => 'raw',
                'value' => function ($model) {
                    return Html::img($model->imageUrl, ['alt' => $model->name, 'loading' => 'lazy', 'decoding' => 'async', 'style' => 'width:48px;height:48px;object-fit:contain']);
                },
            ],

           // 'id',
            'name',
            'description',
            'brand',
            [
                'attribute' =>'bprice',
                'format'=>['decimal',2],
            ],
            [
                'attribute' =>'sprice',
                'format'=>['decimal',2],
            ],
             //'vat',
            // 'uid',
             'unit',
            //'supplier',
            //'sphone',

            ['class' => 'yii\grid\ActionColumn',
            'header' => 'Action',
            'template' => '{view} {update}',
                'buttons' => [
                    'view' => function ($url, $model) {
                        return Html::a('<span class="glyphicon glyphicon-eye-open"></span>', $url, 
                        [
                            'title' => 'View',
                             'class'=>'btn btn-primary btn-xs',
                        ]);
                    },
                    'update' => function ($url, $model) {
                        return Html::a('<span class="glyphicon glyphicon-pencil"></span>', $url, 
                        [
                            'title' => 'Update',
                             'class'=>'btn btn-info btn-xs',
                        ]);
                    },
                  
                ],
            ],
        ],
    ]); ?>
<?php Pjax::end(); ?></div>
