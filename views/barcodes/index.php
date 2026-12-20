<?php

use yii\helpers\Html;
use yii\grid\GridView;

$this->title = 'Item Barcodes';
$this->params['breadcrumbs'][] = ['label' => 'Settings'];
$this->params['breadcrumbs'][] = $this->title;
?>
<div class="barcode-index">
    <p>Generate a Code 128 barcode, then print its label and attach it to the item.</p>
    <?= Html::beginForm(['index'], 'get', ['class' => 'form-inline']) ?>
    <?= Html::textInput('q', $q, ['class' => 'form-control', 'placeholder' => 'Search item or barcode', 'aria-label' => 'Search item or barcode']) ?>
    <?= Html::submitButton('Search', ['class' => 'btn btn-primary']) ?>
    <?= Html::endForm() ?>
    <?= GridView::widget([
        'dataProvider' => $provider,
        'columns' => [
            ['class' => 'yii\grid\SerialColumn'],
            'name',
            'barcode',
            [
                'label' => 'Action',
                'format' => 'raw',
                'value' => function ($item) {
                    if ($item->barcode) {
                        return Html::a('Print label', ['print', 'id' => $item->id], [
                            'class' => 'btn btn-success btn-sm', 'target' => '_blank', 'rel' => 'noopener',
                        ]);
                    }
                    return Html::a('Generate', ['generate', 'id' => $item->id], [
                        'class' => 'btn btn-primary btn-sm', 'data-method' => 'post',
                    ]);
                },
            ],
        ],
    ]) ?>
</div>
