<?php

namespace app\controllers;

use Yii;
use app\models\User;
use app\models\Items;
use app\models\Branch;
use yii\web\Controller;
use app\models\Quantity;
use yii\helpers\ArrayHelper;
use yii\filters\VerbFilter;
use app\models\QuantityTotal;
use yii\data\ActiveDataProvider;
use app\models\QuantitySearch;
use yii\filters\AccessControl;
use yii\web\NotFoundHttpException;

/**
 * QuantityController implements the CRUD actions for Quantity model.
 */
class QuantityController extends Controller
{
    /**
     * @inheritdoc
     */
    public function behaviors()
    {
        return [
            'verbs' => [
                'class' => VerbFilter::className(),
                'actions' => [
                    'delete' => ['POST'],
                ],
            ],
            'access' => [
                'class' => AccessControl::className(),
                'rules' => [
                    [
                        'actions' => ['login','error'],
                        'allow' => true,
                    ],
                    [
                        'allow' => true,
                        'roles' => ['@'],
                    ],
                ],
            ],
        ];
    }

    /**
     * Lists all Quantity models.
     * @return mixed
     */
    public function actionIndex()
    {
        $searchModel = new QuantitySearch();
        $user = Yii::$app->user->identity;
        $dataProvider = $searchModel->search(Yii::$app->request->queryParams, $user->branch_id);

        $branchQuery = Branch::find()->orderBy(['name' => SORT_ASC]);
        \app\components\BranchAccess::apply($branchQuery, 'id', $user->branch_id);
        $branchOptions = ArrayHelper::map($branchQuery->all(), 'id', 'name');

        return $this->render('index', [
            'searchModel' => $searchModel,
            'dataProvider' => $dataProvider,
            'branchOptions' => $branchOptions,
        ]);
    }

    /**
     * Displays a single Quantity model.
     * @param integer $id
     * @return mixed
     */
    public function actionView($id)
    {
        return $this->render('view', [
            'model' => $this->findModel($id),
        ]);
    }

    /**
     * Creates a new Quantity model.
     * If creation is successful, the browser will be redirected to the 'view' page.
     * @return mixed
     */
    private function stockProvider($branchId)
    {
        $search = Yii::$app->request->get('stock_q', '');
        $search = is_string($search) ? trim($search) : '';
        $search = preg_replace('/[\\s\\x{00A0}\\x{200B}\\x{FEFF}]+/u', ' ', $search) ?? '';
        $query = (new \yii\db\Query())
            ->select(['I.id', 'I.name', 'I.bprice', 'I.sprice', 'I.vat', 'Q.quantity_t', 'Q.last_update'])
            ->from(['I' => 'items'])
            ->leftJoin(['Q' => 'quantity_total'], 'I.id = Q.item_id');
        \app\components\BranchAccess::apply($query, 'I.branch_id', $branchId);
        if ($search !== '') {
            foreach (preg_split('/\\s+/u', $search, -1, PREG_SPLIT_NO_EMPTY) as $word) {
                $query->andWhere([
                    'like',
                    new \yii\db\Expression('LOWER(I.name)'),
                    mb_strtolower($word, 'UTF-8'),
                ]);
            }
        }
        $query->orderBy(['Q.quantity_t' => SORT_DESC, 'I.name' => SORT_ASC, 'I.id' => SORT_ASC]);
        return new ActiveDataProvider([
            'query' => $query,
            'key' => 'id',
            'sort' => false,
            'pagination' => ['pageSize' => 20],
        ]);
    }

    public function actionCreate()
    {
        $branchId = User::findOne(Yii::$app->user->id)->branch_id;

        $dataProvider = $this->stockProvider($branchId);

        $model = new Quantity();
        $modelTotal = new QuantityTotal();

        $itemQuery = Items::find();
        \app\components\BranchAccess::apply($itemQuery, 'branch_id', $branchId);
        $allItems = $itemQuery->all();

        if ($model->load(Yii::$app->request->post())) {

            $check_found = QuantityTotal::find()
            ->where(['item_id'=>$model->item_id])->count();
            if($check_found > 0){
                $update_curent_quantity = QuantityTotal::find()->where(['item_id'=>$model->item_id])->one();
                $last_update = date('Y-m-d');
                $connection = \Yii::$app->db;
                $connection->createCommand("UPDATE quantity_total SET quantity_t = '".$model->quantity."' + '".$update_curent_quantity->quantity_t."',last_update = '".$last_update."' WHERE item_id='".$model->item_id."'")
                    ->execute();
            }else {

                $modelTotal->last_update = date('Y-m-d');
                $modelTotal->quantity_t = $model->quantity;
                $modelTotal->item_id = $model->item_id;
                $modelTotal->save(false);
            }
            $model->q_date = date('Y-m-d');
            $model->user_id= Yii::$app->user->id;
            $model->save(false);
           // return $this->redirect(['view', 'id' => $model->id]);
            return $this->redirect('create');
        } else {
            return $this->render('create', [
                'model' => $model,
                'provider_quantity'=>$dataProvider->getModels(),
                'provider' => $dataProvider,
                'allItems' => $allItems,
            ]);
        }
    }
    public function actionStock(){
        $branchId = User::findOne(Yii::$app->user->id)->branch_id;
        $dataProvider = $this->stockProvider($branchId);
        return $this->render('stock',[
            'provider_items' => $dataProvider->getModels(),'provider' => $dataProvider
            ,]);

    }

    /**
     * Updates an existing Quantity model.
     * If update is successful, the browser will be redirected to the 'view' page.
     * @param integer $id
     * @return mixed
     */
    public function actionUpdate($id)
    {
        $model = $this->findModel($id);

        if ($model->load(Yii::$app->request->post()) && $model->save()) {
            return $this->redirect(['view', 'id' => $model->id]);
        } else {
            return $this->render('update', [
                'model' => $model,
            ]);
        }
    }

    /**
     * Deletes an existing Quantity model.
     * If deletion is successful, the browser will be redirected to the 'index' page.
     * @param integer $id
     * @return mixed
     */
    public function actionDelete($id)
    {
        $this->findModel($id)->delete();

        return $this->redirect(['index']);
    }

    /**
     * Finds the Quantity model based on its primary key value.
     * If the model is not found, a 404 HTTP exception will be thrown.
     * @param integer $id
     * @return Quantity the loaded model
     * @throws NotFoundHttpException if the model cannot be found
     */
    protected function findModel($id)
    {
        if (($model = Quantity::findOne($id)) !== null) {
            return $model;
        } else {
            throw new NotFoundHttpException('The requested page does not exist.');
        }
    }
}
