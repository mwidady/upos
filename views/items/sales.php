<?php

use yii\helpers\Url;
use yii\helpers\Json;
use yii\helpers\Html;
use app\components\AppGridView as GridView;
use kartik\select2\Select2;
use yii\widgets\ActiveForm;
use yii\widgets\Pjax;
use yii\web\JsExpression;

$this->title = 'Sales';
$this->registerCss(<<<CSS
.sale-item-select-option,
.sale-item-select-selection {
    display: inline-flex;
    align-items: center;
    gap: 8px;
    max-width: 100%;
}
.sale-item-select-option img,
.sale-item-select-selection img {
    width: 34px;
    height: 34px;
    flex: 0 0 34px;
    object-fit: contain;
    background: #fff;
    border-radius: 3px;
}
CSS
);
$customerDetailsUrl = Json::htmlEncode(Url::to(['/items/cdetails']));
$selectedCustomerId = Json::htmlEncode((string) $customer->id);
$scanUrl = Json::htmlEncode(Url::to(['/items/scan-barcode']));
$this->registerJs("jQuery(function($) {
    if (window.saleBarcodeKeyHandler) {
        document.removeEventListener('keydown', window.saleBarcodeKeyHandler, true);
    }
    window.saleBarcodeKeyHandler = function(e) {
        if (e.key !== 'Enter' || !$(e.target).is('.select2-search__field')) return;
        var select = $('#items-name');
        if (!select.length || !select.data('select2') || !select.data('select2').isOpen()) return;
        var code = $.trim(e.target.value);
        if (code.length < 3) return;
        e.preventDefault();
        e.stopImmediatePropagation();
        var highlighted = $('.select2-container--open .select2-results__option--highlighted');
        var input = $(e.target);
        if (input.data('barcodePending')) return;
        input.data('barcodePending', true);
        $.getJSON({$scanUrl}, {code: code}).done(function(item) {
            if (!input.closest('html').length) return;
            if (item.id) {
                select.select2('close');
                select.append(new Option(item.text, item.id, true, true)).trigger('change');
            } else if ($.trim(input.val()) === code) {
                var current = $('.select2-container--open .select2-results__option--highlighted');
                if (current.length && current.text().toLowerCase().indexOf(code.toLowerCase()) !== -1) {
                    current.trigger('mouseup');
                }
            }
        }).fail(function() {
            input.attr('title', 'Barcode lookup failed. Please try again.');
        }).always(function() { input.removeData('barcodePending'); });
    };
    document.addEventListener('keydown', window.saleBarcodeKeyHandler, true);
    var customerDetailsUrl = {$customerDetailsUrl};
    $('#customers-id').on('change', function() {
        var customerId = $(this).val();
        if (!customerId) {
            $('#cdetails').empty();
            return;
        }
        $.get(customerDetailsUrl, {id: customerId}, function(data) {
            $('#cdetails').html(data);
        });
    });
    if ({$selectedCustomerId}) {
        $.get(customerDetailsUrl, {id: {$selectedCustomerId}}, function(data) {
            $('#cdetails').html(data);
        });
    }
});");

?>

<div class="container-fluid">
<div class="row-fluid">
    <div class="span8">
        <div class="widget-box">
            <div class="widget-title"> <span class="icon icon-list">
            </span>
                <h5>Sales</h5>
            </div>
            <?php Pjax::begin([
                'id' => 'sales-cart-pjax',
                'enablePushState' => false,
                'timeout' => 15000,
            ]); ?>
            <div class="widget-content">
                <center>
                    <?php $form = ActiveForm::begin(
                        [
                            'method' => 'POST',
                            'action' => ['sales'],
                            'enableClientValidation' => false,
                            'enableAjaxValidation' => false,
                            'options' => ['data-pjax' => 1],
                        ]); ?>
                   <table style="width:60%">
                       <tr>
                  
                           <td style="padding-top:14px;">
                <?php
                echo $form->field($model, 'name')->widget(Select2::classname(), [
                'model' => $model,
                'data' => [],
                'attribute' => 'name',
                'options' => [
                    'placeholder' => 'Select item, type 3+ characters or scan barcode',
                    'onchange' => '$(this.form).trigger("submit")',
                    'class' => 'span12',
                    'style' => 'margin-top:25px; width:100%;',
                ],
                'pluginOptions' => [
                'allowClear' => true,
                'minimumInputLength' => 3,
                'templateResult' => new JsExpression('function(item) {
                    if (!item.id) { return item.text; }
                    var $option = $("<span>", {"class": "sale-item-select-option"});
                    $("<img>", {src: item.image, alt: ""}).appendTo($option);
                    $("<span>").text(item.text || "").appendTo($option);
                    return $option;
                }'),
                'templateSelection' => new JsExpression('function(item) {
                    if (!item.id) { return item.text; }
                    var $selection = $("<span>", {"class": "sale-item-select-selection"});
                    $("<img>", {src: item.image || "images/no-image.svg", alt: ""}).appendTo($selection);
                    $("<span>").text(item.text || "").appendTo($selection);
                    return $selection;
                }'),
                'ajax' => [
                    'url' => Url::to(['/items/search-sale-items']),
                    'dataType' => 'json',
                    'delay' => 250,
                    'data' => new JsExpression('function(params) { return {q: params.term, page: params.page || 1}; }'),
                    'processResults' => new JsExpression('function(data) { return {results: data.results, pagination: {more: data.more}}; }'),
                ],
                'width' => '100%',
                ],
                ])->label(false);?>
           </td>
             <td><?php //e Html::submitButton('Submit', ['class' =>'btn btn-primary']) ?></td>
                       </tr>

                   </table>

                    <?php ActiveForm::end(); ?>
                    <?php
                    if(Yii::$app->session->hasFlash('error')){
                     ?>
                    <div class="alert alert-danger">
                        <?php
                           echo Yii::$app->session->getFlash('error');
                        ?>
                    </div>
                    <?php
                    }
                    ?>
                </center>

<?= GridView::widget([
    'dataProvider' => $dataProvider,
    'filterUrl' => Url::to(['/items/sales']),
    'showPageSummary' => true,
    'panel' => [
        'after' => Html::a(
            '<i class="glyphicon glyphicon-repeat"></i>',
            ['/items/sales'],
            ['data-pjax' => 0, 'class' => 'btn btn-default', 'title' => 'Refresh']
        ),
    ],
    'columns' => [
        ['class' => 'kartik\grid\SerialColumn'],
        'item.name',
        [
            'class' => 'kartik\grid\EditableColumn',
            'attribute' => 'price',
            'value' => 'price',
            'refreshGrid' => true,
            'editableOptions' => [
                'pjaxContainerId' => 'sales-cart-pjax',
                'formOptions' => ['action' => Url::to(['/items/sales'])],
                'ajaxSettings' => ['url' => Url::to(['/items/sales'])],
            ],

        ],
        [
            'class' => 'kartik\grid\EditableColumn',
            'attribute' => 'quantity',
            'value' => 'quantity',
            'refreshGrid' => true,
            'editableOptions' => [
                'pjaxContainerId' => 'sales-cart-pjax',
                'formOptions' => ['action' => Url::to(['/items/sales'])],
                'ajaxSettings' => ['url' => Url::to(['/items/sales'])],
            ],

        ],
        [
            'label' =>'+/-',
            'format' =>'html',
            'value' => function($model){
              //  $rem = '';
                if($model->quantity > 1) {
                    $rem = Html::a('<span class="glyphicon glyphicon-minus"></span>',
                        ['items/removequantity?id='.$model->id],
                        ['class' => 'btn btn-danger btn-number btn-mini', 'data-pjax' => 1]);
                }else{
                    $rem = Html::a('<span class="glyphicon glyphicon-minus"></span>',
                        ['#'], ['class' => 'btn btn-danger btn-number btn-mini', 'data-pjax' => 0]);
                }
                $add = Html::a('<span class="glyphicon glyphicon-plus"></span>',
                ['items/addquantity?id='.$model->id], 
                ['class'=>'btn btn-success btn-number btn-mini', 'data-pjax' => 1]);
                return $rem." ".$add;
            },
        ],
        [
            'label' => 'Total Amount',
            'format'=>['decimal',2],
            'value' => function($model) {
                return $model->quantity * $model->price ;
            },
            'pageSummaryFunc' => GridView::F_SUM,
            'pageSummary' => true
        ],
        [
            'label'=>'Remove',
            'attribute' =>'id',
            'format'=>'html',
            'value' => function($model){
                return Html::a('<i class="icon icon-remove"></i> <span>Remove</span>', ['items/remove?id='.$model->id], ['class'=>'btn btn-primary btn-mini', 'data-pjax' => 1]);
            },

            'pageSummary' =>Html::a('<i class="icon icon-remove"></i> <span>Remove All</span>', ['items/removeall'], ['class'=>'btn btn-danger btn-mini', 'data-pjax' => 1]),
        ],
    ]
]); ?>
</div>
            <?php Pjax::end(); ?>
        </div>
    </div>
    <div class="span4">
        <div class="widget-box">
            <div class="widget-title"> <span class="icon icon-list">
            </span>
                <h5>Customer / Company</h5>
            </div>
            <div class="widget-content">

                <?php $form = ActiveForm::begin(['action' => ['/items/sell'], 'enableAjaxValidation' => false]); ?>
                <label>Company Name</label>
                <?=
                $form->field($customer, 'id')->widget(Select2::classname(), [
                    'data' => $customerOptions,
                    'options' => [
                        'placeholder' => 'Search customer or company ...',
                    ],
                    'pluginOptions' => [
                        'allowClear' => true,
                        'minimumInputLength' => 0,
                        'ajax' => [
                            'url' => Url::to(['/items/search-sale-customers']),
                            'dataType' => 'json',
                            'delay' => 250,
                            'data' => new JsExpression('function(params) { return {q: params.term, page: params.page || 1}; }'),
                            'processResults' => new JsExpression('function(data) { return {results: data.results, pagination: {more: data.more}}; }'),
                        ],
                    ],
                ])->label(false)
                ?>
         
                <hr>

                <div id="cdetails"></div>

                    <?= Html::a('<i class="icon icon-stop"></i>
                    <span>Cancel</span>', ['items/removeall'], ['class'=>'btn btn-info']) ?>
                        <?= Html::submitButton('<i class="icon icon-save"></i> <span>Sell</span>', ['class' => 'btn btn-success']) ?>

                    <?php ActiveForm::end(); ?>
            </div>
        </div>

    </div>
</div>
</div>
