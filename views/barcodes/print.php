<?php

use yii\helpers\Html;
?>
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <title>Item barcode label</title>
    <style>
        @page { margin: 5mm; }
        body { font-family: Arial, sans-serif; color: #000; }
        .label-print { width: 65mm; padding: 3mm; text-align: center; box-sizing: border-box; }
        .label-print svg { width: 100%; height: 17mm; display: block; }
        .item-name { font-size: 12pt; font-weight: bold; overflow-wrap: anywhere; }
        .code { font: 10pt monospace; }
        @media print { .print-controls { display: none; } }
    </style>
</head>
<body>
    <p class="print-controls"><button type="button" onclick="window.print()">Print label</button></p>
    <div class="label-print">
        <div class="item-name"><?= Html::encode($item->name) ?></div>
        <?= $svg ?>
        <div class="code"><?= Html::encode($item->barcode) ?></div>
    </div>
</body>
</html>
