<?php

use yii\helpers\Html;
use yii\widgets\ActiveForm;

$this->title = 'Reset Data';
$this->params['breadcrumbs'][] = ['label' => 'Settings'];
$this->params['breadcrumbs'][] = $this->title;
?>
<div class="data-reset">
    <div class="alert alert-warning">
        <strong>Permanent operation.</strong> Resetting deletes the selected station's data.
        Back up the database first. Users, branches, stations, expense types and audit history are retained.
    </div>

    <div class="panel panel-default">
        <div class="panel-heading"><strong>Choose reset criteria</strong></div>
        <div class="panel-body">
            <?php $form = ActiveForm::begin(['action' => ['preview'], 'method' => 'post']); ?>
            <div class="form-group">
                <?= Html::label('Station', 'reset-station') ?>
                <?= Html::dropDownList('station_id', $stationId, $stations, [
                    'id' => 'reset-station', 'class' => 'form-control', 'prompt' => 'Select station', 'required' => true,
                ]) ?>
            </div>
            <div class="form-group">
                <?= Html::label('Data to reset', 'reset-type') ?>
                <?= Html::dropDownList('reset_type', $type, $types, [
                    'id' => 'reset-type', 'class' => 'form-control', 'prompt' => 'Select reset type', 'required' => true,
                ]) ?>
            </div>
            <?= Html::submitButton('Preview affected records', ['class' => 'btn btn-primary']) ?>
            <?php ActiveForm::end(); ?>
        </div>
    </div>

    <?php if ($counts !== null): ?>
        <div class="panel panel-danger">
            <div class="panel-heading"><strong>Review reset</strong></div>
            <div class="panel-body">
                <p><strong>Station:</strong> <?= Html::encode($stations[$stationId] ?? '') ?></p>
                <p><strong>Reset type:</strong> <?= Html::encode($types[$type] ?? '') ?></p>
                <?php if ($type === 'stock'): ?>
                    <p>Stock totals will be set to zero and stock-entry logs deleted. Items and invoices are retained.</p>
                <?php else: ?>
                    <p>Invoice resets delete linked sale lines and payments. Item resets also delete pending sale lines for those items.</p>
                <?php endif; ?>
                <table class="table table-bordered table-striped">
                    <thead><tr><th>Records</th><th>Count</th></tr></thead>
                    <tbody>
                    <?php foreach ($counts as $table => $count): ?>
                        <tr><td><?= Html::encode($labels[$table]) ?></td><td><?= (int) $count ?></td></tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
                <?php $form = ActiveForm::begin(['action' => ['reset'], 'method' => 'post']); ?>
                <?= Html::hiddenInput('reset_token', $token) ?>
                <div class="form-group">
                    <?= Html::label('Type RESET to confirm', 'reset-confirmation') ?>
                    <?= Html::textInput('confirmation', '', [
                        'id' => 'reset-confirmation', 'class' => 'form-control', 'required' => true,
                        'autocomplete' => 'off', 'pattern' => 'RESET',
                    ]) ?>
                </div>
                <?= Html::submitButton('Permanently reset data', ['class' => 'btn btn-danger']) ?>
                <?php ActiveForm::end(); ?>
            </div>
        </div>
    <?php endif; ?>
</div>
