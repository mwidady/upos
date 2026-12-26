<?php

namespace app\controllers;

use Yii;
use app\components\BranchAccess;
use app\components\ItemBarcode;
use app\components\BarcodeSheet;
use app\models\AuditTrail;
use app\models\Items;
use yii\data\ActiveDataProvider;
use yii\filters\AccessControl;
use yii\filters\VerbFilter;
use yii\web\Controller;
use yii\web\NotFoundHttpException;
use yii\web\BadRequestHttpException;
use yii\web\Response;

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
            'verbs' => ['class' => VerbFilter::class, 'actions' => [
                'generate' => ['POST'], 'generate-all' => ['POST'],
            ]],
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
        $this->generateMissingBarcode($item->id);
        return $this->redirect(['index']);
    }

    public function actionGenerateAll()
    {
        $lastId = 0;
        $generated = 0;
        $failed = 0;
        do {
            $ids = $this->itemQuery()
                ->select('id')
                ->andWhere(['or', ['barcode' => null], ['barcode' => '']])
                ->andWhere(['>', 'id', $lastId])
                ->orderBy(['id' => SORT_ASC])
                ->limit(200)
                ->column();
            foreach ($ids as $id) {
                $lastId = $id;
                try {
                    $generated += (int) $this->generateMissingBarcode($id);
                } catch (\yii\db\IntegrityException $exception) {
                    $failed++;
                    Yii::error($exception, __METHOD__);
                }
            }
        } while (count($ids) === 200);

        Yii::$app->session->setFlash($failed ? 'warning' : 'success',
            "Generated {$generated} barcode(s)." . ($failed ? " Failed: {$failed}." : ''));
        return $this->redirect(['index']);
    }

    private function generateMissingBarcode($id)
    {
        for ($attempt = 0; $attempt < 5; $attempt++) {
            $code = ItemBarcode::generate();
            try {
                $changed = Items::updateAll(['barcode' => $code], ['and', ['id' => $id],
                    ['or', ['barcode' => null], ['barcode' => '']]]);
            } catch (\yii\db\IntegrityException $exception) {
                if ($attempt === 4) {
                    throw $exception;
                }
                continue;
            }
            if ($changed) {
                AuditTrail::record(AuditTrail::ACTION_UPDATE, 'Items', $id, [], ['barcode' => $code], 'Generated item barcode');
            }
            return (bool) $changed;
        }
        return false;
    }

    public function actionPrint($id)
    {
        $item = $this->findItem($id);
        if (!$item->barcode) {
            throw new NotFoundHttpException('Generate a barcode for this item first.');
        }
        return $this->renderPartial('print', ['item' => $item, 'svg' => ItemBarcode::svg($item->barcode)]);
    }

    public function actionSheet($width = 65, $height = 20, $gap = 2, $columns = 35)
    {
        foreach ([[$width, 25, 100], [$height, 14, 60], [$gap, 1, 10]] as $dimension) {
            if (!is_numeric($dimension[0]) || $dimension[0] < $dimension[1] || $dimension[0] > $dimension[2]) {
                throw new BadRequestHttpException('Invalid label dimensions.');
            }
        }
        if (!is_scalar($columns) || !preg_match('/^[0-9]+$/D', (string) $columns)
            || (int) $columns < 1 || (int) $columns > 100
            || 6 + (int) $columns * (float) $width + ((int) $columns - 1) * (float) $gap > 5000) {
            throw new BadRequestHttpException('Choose 1 to 100 labels per row with a total width no greater than 5000 mm.');
        }
        $sheet = new BarcodeSheet((float) $width, (float) $height, (float) $gap, Yii::getAlias('@runtime'), (int) $columns);
        $count = 0;
        $query = $this->itemQuery()->select(['name', 'barcode'])
            ->andWhere(['not', ['barcode' => null]])
            ->andWhere(['<>', 'barcode', ''])->orderBy(['id' => SORT_ASC])->asArray();
        foreach ($query->each(200) as $item) {
            if ($sheet->add($item['name'], $item['barcode'])) {
                $count++;
            }
        }
        if (!$count) {
            Yii::$app->session->setFlash('warning', 'No printable barcodes found. Generate missing barcodes first.');
            return $this->redirect(['index']);
        }
        return Yii::$app->response->sendContentAsFile($sheet->output(), 'item-barcode-sheets.pdf', [
            'mimeType' => 'application/pdf', 'inline' => true,
        ]);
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
