<?php

namespace app\controllers;

use Yii;
use app\components\StationDataReset;
use app\models\AuditTrail;
use app\models\Stations;
use yii\filters\AccessControl;
use yii\filters\VerbFilter;
use yii\helpers\ArrayHelper;
use yii\web\Controller;
use yii\web\ForbiddenHttpException;

class DataResetController extends Controller
{
    public static function canReset()
    {
        $user = Yii::$app->user;
        return !$user->isGuest && (
            $user->can('Reset Station Data') ||
            $user->can('Manage Role') ||
            $user->can('admin') ||
            $user->can('super-admin') ||
            $user->can('superadmin')
        );
    }

    public function behaviors()
    {
        return [
            'access' => [
                'class' => AccessControl::class,
                'rules' => [
                    [
                        'allow' => true,
                        'matchCallback' => function () {
                            return self::canReset();
                        },
                    ],
                ],
            ],
            'verbs' => [
                'class' => VerbFilter::class,
                'actions' => [
                    'index' => ['GET'],
                    'preview' => ['POST'],
                    'reset' => ['POST'],
                ],
            ],
        ];
    }

    public function actionIndex()
    {
        return $this->renderPage();
    }

    public function actionPreview()
    {
        $stationId = Yii::$app->request->post('station_id');
        $type = Yii::$app->request->post('reset_type');
        Yii::$app->session->remove('station_data_reset');

        try {
            $counts = (new StationDataReset(Yii::$app->db))->preview($stationId, $type);
            $token = Yii::$app->security->generateRandomString();
            Yii::$app->session->set('station_data_reset', [
                'station_id' => (int) $stationId,
                'type' => $type,
                'counts' => $counts,
                'token' => $token,
                'expires' => time() + 600,
                'user_id' => Yii::$app->user->id,
            ]);
            return $this->renderPage($stationId, $type, $counts, $token);
        } catch (\DomainException $exception) {
            Yii::$app->session->setFlash('error', $exception->getMessage());
            return $this->renderPage($stationId, $type);
        }
    }

    public function actionReset()
    {
        $session = Yii::$app->session;
        $pending = $session->get('station_data_reset');
        $token = Yii::$app->request->post('reset_token');
        if (!$pending || $pending['expires'] < time() || $pending['user_id'] !== Yii::$app->user->id
            || !is_string($token) || !hash_equals($pending['token'], $token)) {
            $session->remove('station_data_reset');
            $session->setFlash('error', 'The reset preview has expired. Please preview again.');
            return $this->redirect(['index']);
        }
        if (Yii::$app->request->post('confirmation') !== 'RESET') {
            $session->setFlash('error', 'Type RESET exactly to confirm.');
            return $this->redirect(['index']);
        }

        $session->remove('station_data_reset');
        try {
            (new StationDataReset(Yii::$app->db))->reset(
                $pending['station_id'],
                $pending['type'],
                $pending['counts'],
                function ($counts) use ($pending) {
                    if (!AuditTrail::record(
                        AuditTrail::ACTION_DELETE,
                        'StationDataReset',
                        $pending['station_id'],
                        ['counts' => $counts],
                        ['reset_type' => $pending['type']],
                        'Station data reset: ' . $pending['type']
                    )) {
                        throw new \RuntimeException('Unable to record the reset audit trail.');
                    }
                }
            );
            $session->setFlash('success', 'The selected station data was reset successfully.');
        } catch (\DomainException $exception) {
            $session->setFlash('error', $exception->getMessage());
        } catch (\Throwable $exception) {
            Yii::error($exception, __METHOD__);
            $session->setFlash('error', 'The reset failed. No changes were committed. Please contact your administrator.');
        }
        return $this->redirect(['index']);
    }

    private function renderPage($stationId = null, $type = null, $counts = null, $token = null)
    {
        $stations = ArrayHelper::map(Stations::find()->orderBy(['name' => SORT_ASC])->all(), 'id', 'name');
        return $this->render('index', [
            'stations' => $stations,
            'types' => StationDataReset::options(),
            'labels' => StationDataReset::labels(),
            'stationId' => $stationId,
            'type' => $type,
            'counts' => $counts,
            'token' => $token,
        ]);
    }
}
