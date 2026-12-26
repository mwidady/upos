<?php

use yii\helpers\Html;
use yii\grid\GridView;

$this->title = 'Item Barcodes';
$this->params['breadcrumbs'][] = ['label' => 'Settings'];
$this->params['breadcrumbs'][] = $this->title;
?>
<div class="barcode-index">
    <?php foreach (['success', 'warning'] as $type): ?>
        <?php if (Yii::$app->session->hasFlash($type)): ?>
            <div class="alert alert-<?= $type ?>"><?= Html::encode(Yii::$app->session->getFlash($type)) ?></div>
        <?php endif; ?>
    <?php endforeach; ?>
    <?= Html::a('Generate all missing barcodes', ['generate-all'], [
        'class' => 'btn btn-primary',
        'data-method' => 'post',
        'data-confirm' => 'Generate barcodes for all items without one in your accessible branches? Existing barcodes will be kept.',
    ]) ?>
    <p>Generate a Code 128 barcode, then print its label and attach it to the item.</p>
    <div class="well">
        <strong>Print all barcode labels</strong>
        <p>Set labels per row, physical label size and cutting gap. Prints all accessible items with barcodes, not just this page.</p>
        <?= Html::beginForm(['sheet'], 'get', ['class' => 'form-inline', 'target' => '_blank']) ?>
        <?= Html::label('Labels per row', 'label-columns') ?>
        <?= Html::input('number', 'columns', 35, ['id' => 'label-columns', 'min' => 1, 'max' => 100, 'step' => 1, 'required' => true, 'class' => 'form-control']) ?>
        <?= Html::label('Width (mm)', 'label-width') ?>
        <?= Html::input('number', 'width', 65, ['id' => 'label-width', 'min' => 25, 'max' => 100, 'step' => '0.1', 'required' => true, 'class' => 'form-control']) ?>
        <?= Html::label('Height (mm)', 'label-height') ?>
        <?= Html::input('number', 'height', 20, ['id' => 'label-height', 'min' => 14, 'max' => 60, 'step' => '0.1', 'required' => true, 'class' => 'form-control']) ?>
        <?= Html::label('Gap (mm)', 'label-gap') ?>
        <?= Html::input('number', 'gap', 2, ['id' => 'label-gap', 'min' => 1, 'max' => 10, 'step' => '0.1', 'required' => true, 'class' => 'form-control']) ?>
        <?= Html::submitButton('Open bulk PDF', ['class' => 'btn btn-success']) ?>
        <?= Html::endForm() ?>
        <p>Print at actual size (100%), not fit to page. Test a small section with your scanner before printing the roll.</p>
    </div>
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
