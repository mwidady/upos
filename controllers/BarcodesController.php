<?php

namespace app\controllers;

use Yii;
use app\components\BranchAccess;
use app\components\ItemBarcode;
use app\models\AuditTrail;
use app\models\Items;
use yii\data\ActiveDataProvider;
use yii\filters\AccessControl;
use yii\filters\VerbFilter;
use yii\web\Controller;
use yii\web\NotFoundHttpException;

class BarcodesController extends Controller
{
    public static function canManage()
    {
        return !Yii::$app->user->isGuest && Yii::$app->user->can('Manage Item');
    }

    public function behaviors()
    {
        return [
            'access' => [
                'class' => AccessControl::class,
                'rules' => [['allow' => true, 'matchCallback' => function () { return self::canManage(); }]],
            ],
            'verbs' => ['class' => VerbFilter::class, 'actions' => ['generate' => ['POST']]],
        ];
    }

    public function actionIndex($q = '')
    {
        $query = $this->itemQuery()->orderBy(['id' => SORT_DESC]);
        if (is_string($q) && $q !== '') {
            $query->andWhere(['or', ['like', 'name', $q], ['like', 'barcode', $q]]);
        }
        return $this->render('index', [
            'q' => $q,
            'provider' => new ActiveDataProvider(['query' => $query, 'pagination' => ['pageSize' => 25]]),
        ]);
    }

    public function actionGenerate($id)
    {
        $item = $this->findItem($id);
        if (!$item->barcode) {
            for ($attempt = 0; $attempt < 5; $attempt++) {
                $code = ItemBarcode::generate();
                try {
                    $changed = Items::updateAll(['barcode' => $code], ['and', ['id' => $item->id],
                        ['or', ['barcode' => null], ['barcode' => '']]]);
                    if ($changed) {
                        AuditTrail::record(AuditTrail::ACTION_UPDATE, 'Items', $item->id, [], ['barcode' => $code], 'Generated item barcode');
                    }
                    break;
                } catch (\yii\db\IntegrityException $exception) {
                    if ($attempt === 4) {
                        throw $exception;
                    }
                }
            }
        }
        return $this->redirect(['index']);
    }

    public function actionPrint($id)
    {
        $item = $this->findItem($id);
        if (!$item->barcode) {
            throw new NotFoundHttpException('Generate a barcode for this item first.');
        }
        return $this->renderPartial('print', ['item' => $item, 'svg' => ItemBarcode::svg($item->barcode)]);
    }

    private function itemQuery()
    {
        $query = Items::find();
        BranchAccess::apply($query, 'branch_id', Yii::$app->user->identity->branch_id);
        return $query;
    }

    private function findItem($id)
    {
        $item = $this->itemQuery()->andWhere(['id' => $id])->one();
        if ($item === null) {
            throw new NotFoundHttpException('Item not found.');
        }
        return $item;
    }
}
