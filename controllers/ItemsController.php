<?php

namespace app\controllers;

use Yii;
use app\models\User;
use kartik\mpdf\Pdf;
use app\models\Items;
use yii\helpers\FileHelper;
use app\models\Batches;
use app\models\Workflow;


use yii\web\Controller;
use app\models\Invoices;
use app\models\Branch;
use app\models\Customers;

use app\models\WorkflowConstant;
use app\models\ItemsSearch;
use yii\filters\VerbFilter;
use app\models\Transactions;
use app\models\Quantity;
use app\models\QuantityTotal;
use yii\data\SqlDataProvider;
use yii\filters\AccessControl;

use yii\data\ActiveDataProvider;
use yii\web\NotFoundHttpException;
use app\models\PaymentTransactions;
use app\components\BranchAccess;

use yii\web\UploadedFile;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Worksheet\Drawing;
use PhpOffice\PhpSpreadsheet\Worksheet\MemoryDrawing;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;



/**
 * ItemsController implements the CRUD actions for Items model.
 */
class ItemsController extends Controller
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

            ], 'access' => [
                'class' => AccessControl::className(),
                //'denyCallback' => function ($rule, $action) {
                //  throw new \Exception('You are not allowed to access this page');
                // },
                'rules' => [
                    [
                        'actions' => ['login', 'error'],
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
     * Lists all Items models.
     * @return mixed
     */
    public function actionIndex()
    {
        $searchModel = new ItemsSearch();
        $dataProvider = $searchModel->search(Yii::$app->request->queryParams);

        return $this->render('index', [
            'searchModel' => $searchModel,
            'dataProvider' => $dataProvider,
        ]);
    }

    /**
     * Displays a single Items model.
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
     * Creates a new Items model.
     * If creation is successful, the browser will be redirected to the 'view' page.
     * @return mixed
     */
    public function actionCreate()
    {
        $model = new Items();

        if ($model->load(Yii::$app->request->post())) {
            $model->imageFile = UploadedFile::getInstance($model, 'imageFile');
            $model->branch_id = User::findOne(Yii::$app->user->id)->branch_id;
            $model->uid = Yii::$app->user->id;

            if ($model->validate()) {
                $imagePath = $this->storeUploadedItemImage($model->imageFile, $model);
                if ($imagePath !== false) {
                    if ($imagePath !== null) {
                        $model->image = $imagePath;
                    }
                    $saved = false;
                    try {
                        $saved = $model->save(false);
                        if ($saved) {
                            return $this->redirect(['view', 'id' => $model->id]);
                        }
                    } finally {
                        if (!$saved) {
                            $this->deleteStoredItemImage($imagePath);
                        }
                    }
                }
            }
        }

        return $this->render('create', ['model' => $model]);
    }
    
    public function actionUpload()
    {
        $model = new Items();
        $session = Yii::$app->session;
        $previewRows = $session->get('item_upload_preview_rows', []);
        $importResults = $session->getFlash('item_upload_results', []);
        $stagingToken = $session->get('item_upload_staging_token');
        $this->removeExpiredItemUploadStaging();

        if (Yii::$app->request->isPost) {
            $submitAction = Yii::$app->request->post('submitAction');

            if ($submitAction === 'preview') {
                $this->removeItemUploadStaging($stagingToken);
                $session->remove('item_upload_preview_rows');
                $session->remove('item_upload_staging_token');
                $previewRows = [];
                $model->excelFile = UploadedFile::getInstance($model, 'excelFile');

                if ($model->validate(['excelFile']) && $model->excelFile) {
                    $stagingToken = bin2hex(random_bytes(16));
                    try {
                        $previewRows = $this->parseUploadRows(
                            $model->excelFile->tempName,
                            $stagingToken,
                            UploadedFile::getInstancesByName('imageFiles')
                        );
                        $session->set('item_upload_preview_rows', $previewRows);
                        $session->set('item_upload_staging_token', $stagingToken);

                        if (empty($previewRows)) {
                            $this->removeItemUploadStaging($stagingToken);
                            $session->remove('item_upload_staging_token');
                            $session->setFlash('error', 'No valid item rows were found in the selected file.');
                        } else {
                            $session->setFlash('success', 'Preview generated. Review the rows below, then click Import Items.');
                        }
                    } catch (\Throwable $exception) {
                        $this->removeItemUploadStaging($stagingToken);
                        $previewRows = [];
                        Yii::error($exception, __METHOD__);
                        $session->setFlash('error', 'The upload could not be previewed: ' . $exception->getMessage());
                    }
                }
            }

            if ($submitAction === 'import') {
                $previewRows = $session->get('item_upload_preview_rows', []);
                $stagingToken = $session->get('item_upload_staging_token');

                if (empty($previewRows)) {
                    $session->setFlash('error', 'Please preview a file before importing.');
                } else {
                    try {
                        $importResults = $this->importPreviewRows($previewRows, $stagingToken);
                    } finally {
                        $this->removeItemUploadStaging($stagingToken);
                        $session->remove('item_upload_preview_rows');
                        $session->remove('item_upload_staging_token');
                        $previewRows = [];
                    }
                }
            }
        }

        return $this->render('upload', [
            'model' => $model,
            'previewRows' => $previewRows,
            'importResults' => $importResults,
            'requiredColumns' => $this->getUploadColumnGuide(),
        ]);
    }

    public function actionDownloadTemplate()
    {
        $spreadsheet = new Spreadsheet();
        $sheet = $spreadsheet->getActiveSheet();
        $sheet->setTitle('Items Upload');

        $columnIndex = 1;
        foreach ($this->getUploadColumnGuide() as $columnDefinition) {
            $heading = is_array($columnDefinition) ? $columnDefinition['label'] : $columnDefinition;
            $column = Coordinate::stringFromColumnIndex($columnIndex++);
            $sheet->setCellValue($column . '1', $heading);
            $sheet->getColumnDimension($column)->setAutoSize(true);
        }

        $lastColumn = Coordinate::stringFromColumnIndex(count($this->getUploadColumnGuide()));
        $sheet->getStyle('A1:' . $lastColumn . '1')->getFont()->setBold(true);
        $sheet->freezePane('A2');
        $sheet->setAutoFilter('A1:' . $lastColumn . '1');

        $example = $spreadsheet->createSheet();
        $example->setTitle('Image Example');
        $example->setCellValue('A1', 'Example only. This sheet is not imported; copy its example row to Items Upload and replace the image filename with your own.');
        $example->mergeCells('A1:G1');
        $example->getStyle('A1')->getAlignment()->setWrapText(true);
        $example->getRowDimension(1)->setRowHeight(34);
        $example->fromArray(['Item Name', 'Description', 'image', 'Brand', 'Buying Price', 'Selling Price', 'Quantity'], null, 'A3');
        $example->fromArray(['Sample Lighting Item', 'Example product row', 'sample-product.jpg', 'Sample Brand', 10000, 15000, 1], null, 'A4');
        $example->getStyle('A3:G3')->getFont()->setBold(true);
        $example->getStyle('A3:G4')->getBorders()->getAllBorders()->setBorderStyle(\PhpOffice\PhpSpreadsheet\Style\Border::BORDER_THIN);
        foreach (range('A', 'G') as $column) {
            $example->getColumnDimension($column)->setAutoSize(true);
        }
        $example->setCellValue('A6', 'Image upload: enter the image filename in column C and select the matching image file(s) on the Upload Items page. You can also insert a picture anchored to column C. Leave C blank to use the default No Image picture.');
        $example->mergeCells('A6:G6');
        $example->getStyle('A6')->getAlignment()->setWrapText(true);
        $example->getRowDimension(6)->setRowHeight(42);

        ob_start();
        (new Xlsx($spreadsheet))->save('php://output');
        $content = ob_get_clean();
        $spreadsheet->disconnectWorksheets();

        return Yii::$app->response->sendContentAsFile(
            $content,
            'items-upload-template.xlsx',
            ['mimeType' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet']
        );
    }

    private function getUploadColumnGuide()
    {
        return [
            'A' => ['label' => 'Item Name', 'database' => 'items.name', 'required' => 'Yes'],
            'B' => ['label' => 'Description', 'database' => 'items.description', 'required' => 'No'],
            'C' => ['label' => 'image', 'database' => 'items.image (stored image path)', 'required' => 'No'],
            'D' => ['label' => 'Brand', 'database' => 'items.brand', 'required' => 'No'],
            'E' => ['label' => 'Buying Price', 'database' => 'items.bprice', 'required' => 'Yes'],
            'F' => ['label' => 'Selling Price', 'database' => 'items.sprice', 'required' => 'Yes'],
            'G' => ['label' => 'Quantity', 'database' => 'quantity_total.quantity_t', 'required' => 'No'],
        ];
    }

    private function parseUploadRows($filePath, $stagingToken, $imageFiles)
    {
        $spreadsheet = IOFactory::load($filePath);
        $worksheet = $spreadsheet->getSheet(0);
        $embeddedImages = $this->stageEmbeddedItemImages($worksheet, $stagingToken);
        $uploadedImages = $this->stageUploadedItemImages($imageFiles, $stagingToken);
        $rows = $worksheet->toArray('', true, false, false);
        array_shift($rows);
        $previewRows = [];

        foreach ($rows as $index => $row) {
            if (empty(array_filter($row, function ($value) {
                return trim((string) $value) !== '';
            }))) {
                continue;
            }

            $rowNumber = $index + 2;
            $imageReference = trim((string) ($row[2] ?? ''));
            $imageStageName = $embeddedImages[$rowNumber] ?? null;
            if ($imageReference !== '') {
                $imageKey = strtolower(basename(str_replace('\\', '/', $imageReference)));
                $imageStageName = $uploadedImages[$imageKey] ?? $imageStageName;
            }

            $previewRows[] = [
                'row_number' => $rowNumber,
                'name' => trim((string) ($row[0] ?? '')),
                'description' => trim((string) ($row[1] ?? '')),
                'image_reference' => $imageReference,
                'image_stage_name' => $imageStageName,
                'image_display' => $imageStageName ? ($imageReference ?: 'Embedded picture') : ($imageReference ? 'Missing file: ' . $imageReference : 'Default (No Image)'),
                'brand' => trim((string) ($row[3] ?? '')),
                'bprice' => trim((string) ($row[4] ?? '')),
                'sprice' => trim((string) ($row[5] ?? '')),
                'quantity' => trim((string) ($row[6] ?? '')),
                'unit' => 'PCS',
            ];
        }

        $spreadsheet->disconnectWorksheets();
        return $previewRows;
    }

    private function importPreviewRows($previewRows, $stagingToken)
    {
        $branchId = User::findOne(Yii::$app->user->id)->branch_id;
        $userId = Yii::$app->user->id;
        $results = ['success_count' => 0, 'error_count' => 0, 'rows' => []];

        foreach ($previewRows as $previewRow) {
            $quantityValue = trim((string) ($previewRow['quantity'] ?? ''));

            if ($quantityValue !== '' && !ctype_digit($quantityValue)) {
                $results['error_count']++;
                $results['rows'][] = $this->uploadResult($previewRow, $quantityValue, 'Failed', 'Quantity must be a non-negative whole number.');
                continue;
            }

            if (!empty($previewRow['image_reference']) && empty($previewRow['image_stage_name'])) {
                $results['error_count']++;
                $results['rows'][] = $this->uploadResult($previewRow, $quantityValue, 'Failed', 'Image file "' . $previewRow['image_reference'] . '" was not found. Select the matching file or leave the image cell blank.');
                continue;
            }

            $item = new Items();
            $item->name = $previewRow['name'];
            $item->description = $previewRow['description'];
            $item->brand = $previewRow['brand'];
            $item->bprice = is_numeric($previewRow['bprice']) ? (float) $previewRow['bprice'] : null;
            $item->sprice = is_numeric($previewRow['sprice']) ? (float) $previewRow['sprice'] : null;
            $item->unit = $previewRow['unit'];
            $item->branch_id = $branchId;
            $item->uid = $userId;

            $storedImagePath = null;
            if (!empty($previewRow['image_stage_name'])) {
                $stagedPath = $this->getItemStagingDirectory($stagingToken) . DIRECTORY_SEPARATOR . basename($previewRow['image_stage_name']);
                $storedImagePath = $this->copyStagedItemImage($stagedPath);
                if ($storedImagePath === false) {
                    $results['error_count']++;
                    $results['rows'][] = $this->uploadResult($previewRow, $quantityValue, 'Failed', 'The selected item image could not be saved. Please preview the spreadsheet again.');
                    continue;
                }
                $item->image = $storedImagePath;
            }

            if (!$item->validate()) {
                $this->deleteStoredItemImage($storedImagePath);
                $results['error_count']++;
                $results['rows'][] = $this->uploadResult($previewRow, $quantityValue, 'Failed', implode('; ', $this->flattenErrors($item->getErrors())));
                continue;
            }

            $transaction = null;

            try {
                $transaction = Yii::$app->db->beginTransaction();
                if (!$item->save(false)) {
                    throw new \RuntimeException('The item could not be saved.');
                }

                if ($quantityValue !== '') {
                    $quantity = (int) $quantityValue;
                    $quantityTotal = new QuantityTotal([
                        'item_id' => $item->id,
                        'quantity_t' => $quantity,
                        'last_update' => date('Y-m-d H:i:s'),
                    ]);
                    $quantityLog = new Quantity([
                        'item_id' => $item->id,
                        'user_id' => $userId,
                        'quantity' => $quantity,
                        'q_date' => date('Y-m-d H:i:s'),
                    ]);

                    if (!$quantityTotal->save() || !$quantityLog->save()) {
                        $stockErrors = array_merge($quantityTotal->getErrors(), $quantityLog->getErrors());
                        throw new \RuntimeException(implode('; ', $this->flattenErrors($stockErrors)));
                    }
                }

                $transaction->commit();
                $results['success_count']++;
                $message = $quantityValue === ''
                    ? 'Item uploaded successfully without an opening quantity.'
                    : 'Item and opening quantity uploaded successfully.';
                $results['rows'][] = $this->uploadResult($previewRow, $quantityValue, 'Imported', $message);
            } catch (\Throwable $exception) {
                if ($transaction && $transaction->isActive) {
                    $transaction->rollBack();
                }
                $this->deleteStoredItemImage($storedImagePath);
                $results['error_count']++;
                $results['rows'][] = $this->uploadResult($previewRow, $quantityValue, 'Failed', $exception->getMessage());
            }
        }

        if ($results['success_count'] > 0) {
            Yii::$app->session->setFlash('success', $results['success_count'] . ' item(s) imported successfully.');
        }
        if ($results['error_count'] > 0) {
            Yii::$app->session->setFlash('error', $results['error_count'] . ' row(s) failed during import. Review the results below.');
        }

        return $results;
    }

    private function uploadResult($previewRow, $quantity, $status, $message)
    {
        return [
            'row_number' => $previewRow['row_number'],
            'name' => $previewRow['name'],
            'image' => $previewRow['image_display'] ?? 'Default (No Image)',
            'quantity' => $quantity,
            'status' => $status,
            'message' => $message,
        ];
    }

    private function flattenErrors($errors)
    {
        $messages = [];
        foreach ($errors as $attributeErrors) {
            foreach ($attributeErrors as $message) {
                $messages[] = $message;
            }
        }
        return $messages;
    }

    private function storeUploadedItemImage($uploadedFile, $model)
    {
        if (!$uploadedFile) {
            return null;
        }

        $imageInfo = @getimagesize($uploadedFile->tempName);
        $extension = $imageInfo ? $this->imageExtensionForMime($imageInfo['mime']) : null;
        if (!$extension || $uploadedFile->size > 5 * 1024 * 1024) {
            $model->addError('imageFile', 'Choose a valid PNG, JPG, GIF, or WebP image under 5 MB.');
            return false;
        }

        $directory = Yii::getAlias('@webroot/uploads/items');
        FileHelper::createDirectory($directory, 0775, true);
        $filename = $this->saveOptimizedItemImage($uploadedFile->tempName, $directory);
        if ($filename === false) {
            $model->addError('imageFile', 'The item image could not be saved.');
            return false;
        }

        return 'uploads/items/' . $filename;
    }

    private function imageExtensionForMime($mime)
    {
        $extensions = [
            'image/png' => 'png',
            'image/jpeg' => 'jpg',
            'image/gif' => 'gif',
            'image/webp' => 'webp',
        ];

        return $extensions[$mime] ?? null;
    }

    private function getItemStagingDirectory($token)
    {
        if (!is_string($token) || !preg_match('/^[a-f0-9]{32}$/', $token)) {
            throw new \InvalidArgumentException('The image upload session expired. Please preview the spreadsheet again.');
        }

        return Yii::getAlias('@runtime/item-upload-staging/' . $token);
    }

    private function stageUploadedItemImages($uploadedFiles, $token)
    {
        $images = [];
        foreach ($uploadedFiles as $uploadedFile) {
            $key = strtolower(basename(str_replace('\\', '/', $uploadedFile->name)));
            if ($key === '' || isset($images[$key])) {
                throw new \InvalidArgumentException('Selected image files must have unique filenames.');
            }
            if ($uploadedFile->error !== UPLOAD_ERR_OK) {
                throw new \InvalidArgumentException('One of the selected item images did not upload successfully.');
            }

            $images[$key] = $this->stageItemImageFile($uploadedFile->tempName, $token);
        }

        return $images;
    }

    private function stageEmbeddedItemImages($worksheet, $token)
    {
        $images = [];
        foreach ($worksheet->getDrawingCollection() as $drawing) {
            [$column, $row] = Coordinate::coordinateFromString($drawing->getCoordinates());
            if (strtoupper($column) !== 'C' || isset($images[(int) $row])) {
                continue;
            }

            if ($drawing instanceof MemoryDrawing) {
                $renderingFunction = $drawing->getRenderingFunction();
                $extension = $this->imageExtensionForMime($drawing->getMimeType());
                if (!$extension || !function_exists($renderingFunction)) {
                    throw new \InvalidArgumentException('An embedded image in column C uses an unsupported image format.');
                }
                $directory = $this->getItemStagingDirectory($token);
                FileHelper::createDirectory($directory, 0775, true);
                $sourcePath = $directory . DIRECTORY_SEPARATOR . bin2hex(random_bytes(16)) . '.' . $extension;
                call_user_func($renderingFunction, $drawing->getImageResource(), $sourcePath);
                $filename = $this->saveOptimizedItemImage($sourcePath, $directory);
                @unlink($sourcePath);
                if ($filename === false) {
                    throw new \RuntimeException('An embedded item image could not be saved.');
                }
                $images[(int) $row] = $filename;
                continue;
            }

            if ($drawing instanceof Drawing) {
                $images[(int) $row] = $this->stageItemImageFile($drawing->getPath(), $token);
            }
        }

        return $images;
    }

    private function stageItemImageFile($sourcePath, $token)
    {
        $directory = $this->getItemStagingDirectory($token);
        FileHelper::createDirectory($directory, 0775, true);
        $filename = $this->saveOptimizedItemImage($sourcePath, $directory);
        if ($filename === false) {
            throw new \RuntimeException('An item image could not be copied into the upload preview.');
        }

        return $filename;
    }

    private function saveOptimizedItemImage($sourcePath, $directory)
    {
        $imageInfo = @getimagesize($sourcePath);
        $sourceExtension = $imageInfo ? $this->imageExtensionForMime($imageInfo['mime']) : null;
        if (!$sourceExtension || @filesize($sourcePath) > 5 * 1024 * 1024) {
            throw new \InvalidArgumentException('Item images must be valid PNG, JPG, GIF, or WebP files under 5 MB.');
        }

        FileHelper::createDirectory($directory, 0775, true);
        $mime = $imageInfo['mime'];
        if (($imageInfo[0] * $imageInfo[1]) > 20000000) {
            $originalFilename = bin2hex(random_bytes(16)) . '.' . $sourceExtension;
            return @copy($sourcePath, $directory . DIRECTORY_SEPARATOR . $originalFilename) ? $originalFilename : false;
        }
        $outputMime = $mime === 'image/gif' ? 'image/png' : $mime;
        if ($outputMime === 'image/webp' && !function_exists('imagewebp')) {
            $outputMime = 'image/png';
        }
        $outputExtension = $this->imageExtensionForMime($outputMime);
        $filename = bin2hex(random_bytes(16)) . '.' . $outputExtension;
        $destination = $directory . DIRECTORY_SEPARATOR . $filename;

        if (!function_exists('imagecreatefromstring')) {
            $originalFilename = bin2hex(random_bytes(16)) . '.' . $sourceExtension;
            return @copy($sourcePath, $directory . DIRECTORY_SEPARATOR . $originalFilename) ? $originalFilename : false;
        }

        $contents = @file_get_contents($sourcePath);
        $source = $contents === false ? false : @imagecreatefromstring($contents);
        if (!$source) {
            $originalFilename = bin2hex(random_bytes(16)) . '.' . $sourceExtension;
            return @copy($sourcePath, $directory . DIRECTORY_SEPARATOR . $originalFilename) ? $originalFilename : false;
        }

        $sourceWidth = imagesx($source);
        $sourceHeight = imagesy($source);
        $scale = min(1, 1200 / max($sourceWidth, $sourceHeight));
        $width = max(1, (int) round($sourceWidth * $scale));
        $height = max(1, (int) round($sourceHeight * $scale));
        $target = imagecreatetruecolor($width, $height);
        if (in_array($mime, ['image/png', 'image/gif', 'image/webp'], true)) {
            imagealphablending($target, false);
            imagesavealpha($target, true);
            imagefill($target, 0, 0, imagecolorallocatealpha($target, 0, 0, 0, 127));
        }
        imagecopyresampled($target, $source, 0, 0, 0, 0, $width, $height, $sourceWidth, $sourceHeight);

        switch ($outputMime) {
            case 'image/jpeg':
                $saved = imagejpeg($target, $destination, 82);
                break;
            case 'image/webp':
                $saved = imagewebp($target, $destination, 82);
                break;
            default:
                $saved = imagepng($target, $destination, 6);
                break;
        }
        imagedestroy($target);
        imagedestroy($source);

        if (!$saved) {
            @unlink($destination);
            return false;
        }

        return $filename;
    }

    private function copyStagedItemImage($stagedPath)
    {
        if (!is_file($stagedPath)) {
            return false;
        }

        $imageInfo = @getimagesize($stagedPath);
        $extension = $imageInfo ? $this->imageExtensionForMime($imageInfo['mime']) : null;
        if (!$extension || @filesize($stagedPath) > 5 * 1024 * 1024) {
            return false;
        }

        $directory = Yii::getAlias('@webroot/uploads/items');
        FileHelper::createDirectory($directory, 0775, true);
        $filename = bin2hex(random_bytes(16)) . '.' . $extension;
        if (!@copy($stagedPath, $directory . DIRECTORY_SEPARATOR . $filename)) {
            return false;
        }

        return 'uploads/items/' . $filename;
    }

    private function deleteStoredItemImage($relativePath)
    {
        if (is_string($relativePath) && strpos($relativePath, 'uploads/items/') === 0) {
            $path = Yii::getAlias('@webroot/' . $relativePath);
            if (is_file($path)) {
                @unlink($path);
            }
        }
    }

    private function removeItemUploadStaging($token)
    {
        if (is_string($token) && preg_match('/^[a-f0-9]{32}$/', $token)) {
            $directory = Yii::getAlias('@runtime/item-upload-staging/' . $token);
            if (is_dir($directory)) {
                FileHelper::removeDirectory($directory);
            }
        }
    }

    private function removeExpiredItemUploadStaging()
    {
        $directory = Yii::getAlias('@runtime/item-upload-staging');
        if (!is_dir($directory)) {
            return;
        }

        $expireBefore = time() - 24 * 60 * 60;
        foreach (glob($directory . DIRECTORY_SEPARATOR . '*', GLOB_ONLYDIR) as $stagingDirectory) {
            if (@filemtime($stagingDirectory) < $expireBefore) {
                FileHelper::removeDirectory($stagingDirectory);
            }
        }
    }
    

    /**
     * Updates an existing Items model.
     * If update is successful, the browser will be redirected to the 'view' page.
     * @param integer $id
     * @return mixed
     */
    public function actionUpdate($id)
    {
        $model = $this->findModel($id);

        if ($model->load(Yii::$app->request->post())) {
            $model->imageFile = UploadedFile::getInstance($model, 'imageFile');
            if ($model->validate()) {
                $imagePath = $this->storeUploadedItemImage($model->imageFile, $model);
                if ($imagePath !== false) {
                    if ($imagePath !== null) {
                        $model->image = $imagePath;
                    }
                    $saved = false;
                    try {
                        $saved = $model->save(false);
                        if ($saved) {
                            return $this->redirect(['view', 'id' => $model->id]);
                        }
                    } finally {
                        if (!$saved) {
                            $this->deleteStoredItemImage($imagePath);
                        }
                    }
                }
            }
        }

        return $this->render('update', ['model' => $model]);
    }

    public function actionRemove($id)
    {
        $connection = \Yii::$app->db;
        $connection->createCommand()
            ->delete('transactions', 'id =' . $id)
            ->execute();
        if (Yii::$app->request->isPjax) {
            return $this->renderSalesPage();
        }
        return $this->redirect(['sales']);
    }
    public function actionRemoveall()
    {
        $connection = \Yii::$app->db;

        $connection->createCommand("DELETE FROM transactions WHERE user_id ='" . Yii::$app->user->id . "' AND status = 'unsold'")
            ->execute();
        if (Yii::$app->request->isPjax) {
            return $this->renderSalesPage();
        }
        return $this->redirect(['sales']);
    }

    public function actionAddquantity($id)
    {
        $check_item_id = Transactions::find()->where(['id' => $id])->one();

        $check_quantity = QuantityTotal::find()->where(['item_id' => $check_item_id->item_id])->one();

        if ($check_item_id->quantity == $check_quantity->quantity_t) {
            \Yii::$app->getSession()->setFlash('error', 'Product out of stock');
        } else {
            $connection = \Yii::$app->db;
            $connection->createCommand('UPDATE transactions SET quantity = quantity + 1 WHERE id=' . $id)
                ->execute();
        }


        if (Yii::$app->request->isPjax) {
            return $this->renderSalesPage();
        }
        return $this->redirect(['sales', 'show_customer' => '1']);
    }

    public function actionRemovequantity($id)
    {
        $connection = \Yii::$app->db;
        $connection->createCommand(
            'UPDATE transactions 
                SET quantity = quantity - 1 
                WHERE id=' . $id
        )
            ->execute();
        if (Yii::$app->request->isPjax) {
            return $this->renderSalesPage();
        }
        return $this->redirect(['sales', 'show_customer' => '1']);
    }

    public function actionSell()
    {
        $user = Yii::$app->user->identity;
        $userId = (int) $user->id;
        $branchId = $user->branch_id;
        $customerPost = Yii::$app->request->post('Customers', []);
        $customerId = isset($customerPost['id']) ? (int) $customerPost['id'] : 0;
        $db = Yii::$app->db;

        $customerQuery = Customers::find()->where(['id' => $customerId]);
        BranchAccess::apply($customerQuery, 'branch_id', $branchId);
        $customer = $customerQuery->one();
        if (!$customer) {
            Yii::$app->session->setFlash('error', 'Select a valid customer for this branch before selling.');
            return $this->redirect(['sales', 'show_customer' => 1]);
        }

        $cartSummary = (new \yii\db\Query())
            ->select([
                'line_count' => 'COUNT(*)',
                'item_count' => 'COUNT(DISTINCT item_id)',
                'cart_total' => 'COALESCE(SUM(price * quantity), 0)',
            ])
            ->from('transactions')
            ->where(['status' => 'unsold', 'user_id' => $userId])
            ->one($db);
        $cartCount = (int) $cartSummary['line_count'];
        $cartItemCount = (int) $cartSummary['item_count'];
        $sumTotal = (float) $cartSummary['cart_total'];
        if ($cartCount === 0) {
            Yii::$app->session->setFlash('error', 'Add at least one item before completing the sale.');
            return $this->redirect(['sales']);
        }

        $stationId = $user->branch ? $user->branch->station_id : null;
        $batch = null;
        $invoiceQuery = Invoices::find()->where(['branch_id' => $branchId]);
        $lastInvoice = $invoiceQuery->orderBy(['created_at' => SORT_DESC, 'id' => SORT_DESC])->one();
        if (!$lastInvoice) {
            if (!$stationId) {
                Yii::$app->session->setFlash('error', 'This user is not assigned to a station. Ask an administrator to configure the branch.');
                return $this->redirect(['sales', 'show_customer' => 1]);
            }
            $batch = Batches::find()
                ->where(['station_id' => $stationId])
                ->orderBy(['created_at' => SORT_DESC, 'id' => SORT_DESC])
                ->one();
            if (!$batch) {
                Yii::$app->session->setFlash('error', 'No invoice number batch is configured for this station. Create a batch before selling.');
                return $this->redirect(['sales', 'show_customer' => 1]);
            }
        }

        $workflowQuery = Workflow::find()
            ->where(['branch_id' => $branchId, 'workflow_code' => WorkflowConstant::PARTIAL_PAYMENT]);
        BranchAccess::apply($workflowQuery, 'branch_id', $branchId);
        $payPartial = $workflowQuery->count();
        $transaction = $db->beginTransaction();
        try {
            $now = $db->createCommand('SELECT NOW()')->queryScalar();
            $inv = new Invoices();
            $inv->amount = $sumTotal;
            $inv->generated_by = $userId;
            $inv->status = 'NOT PAID';
            $inv->created_at = $now;
            $inv->branch_id = $branchId;
            $inv->customer_id = $customerId;
            $inv->invoiceno = $lastInvoice ? $lastInvoice->invoiceno + 1 : $batch->start_at;
            if (!$inv->save(false)) {
                throw new \RuntimeException('Invoice could not be saved.');
            }

            $updatedLines = $db->createCommand()->update('transactions', [
                'status' => 'invoice',
                'ts_time' => $now,
                'customer_id' => $customerId,
                'invoice_id' => $inv->id,
            ], ['status' => 'unsold', 'user_id' => $userId])->execute();
            if ($updatedLines !== $cartCount) {
                throw new \RuntimeException('The cart changed while the sale was being completed. Please retry.');
            }

            $stockRowsUpdated = $db->createCommand(
                'UPDATE quantity_total qt
                 INNER JOIN (
                     SELECT item_id, SUM(quantity) AS sold_quantity
                     FROM transactions
                     WHERE invoice_id = :invoiceId
                     GROUP BY item_id
                 ) sold ON sold.item_id = qt.item_id
                 SET qt.quantity_t = qt.quantity_t - sold.sold_quantity
                 WHERE qt.quantity_t >= sold.sold_quantity',
                [':invoiceId' => $inv->id]
            )->execute();
            if ($stockRowsUpdated < $cartItemCount) {
                throw new \RuntimeException('There is not enough stock to complete this sale. Check the cart quantities and try again.');
            }
            $transaction->commit();
        } catch (\Throwable $e) {
            if ($transaction->isActive) {
                $transaction->rollBack();
            }
            Yii::error($e, __METHOD__);
            Yii::$app->session->setFlash('error', $e instanceof \RuntimeException
                ? $e->getMessage()
                : 'The sale could not be completed. Please try again or contact an administrator.');
            return $this->redirect(['sales', 'show_customer' => 1]);
        }

        $receiptDetailsQuery = (new \yii\db\Query())
            ->select([
                'DISTINCT(T.ts_time) AS pdatetime', 'T.id', 'U.first_name', 'U.last_name',
                'C.clogo', 'I.status', 'C.fname', 'C.lname', 'C.phone', 'C.company',
                'C.address', 'I.invoiceno', 'I.id as inv_id'
            ])
            ->from('transactions T')
            ->innerJoin('customers C', 'T.customer_id = C.id')
            ->innerJoin('user U', 'T.user_id = U.id')
            ->innerJoin('invoices I', 'T.invoice_id = I.id')
            ->where([
                'T.status' => 'invoice',
                'T.invoice_id' => $inv->id,
            ])
            ->orderBy('T.id DESC');
        BranchAccess::apply($receiptDetailsQuery, 'I.branch_id', $branchId);
        $receipt_details = $receiptDetailsQuery->one();

        $receiptItemsQuery = (new \yii\db\Query())
            ->select([
                'T.id', 'I.name', 'T.price',
                'T.quantity', 'I.supplier', 'I.vat',
                'I.unit', 'T.ts_time'
            ])
            ->from('items I')
            ->innerJoin('transactions T', 'T.item_id = I.id')
            ->where(
                [
                    'T.invoice_id' => $inv->id,
                    'T.status' => 'invoice',
                ]
            );
        BranchAccess::apply($receiptItemsQuery, 'I.branch_id', $branchId);
        $receipt_items = $receiptItemsQuery->all();

        $station = $user->branch;

        return $this->render('//invoices/invoice', [
            'receipt_items' => $receipt_items,
            'receipt_details' => $receipt_details,
            'payPartial' => $payPartial,
            'station' => $station
        ]);
    }

    public function actionInvdetails($inv_time)
    {
        $ts_time = $inv_time;
        $branchId = User::findOne(Yii::$app->user->id)->branch_id;

        $receipt_details = (new \yii\db\Query())
            ->select([
                'DISTINCT(T.ts_time) AS pdatetime', 'T.id', 'U.first_name', 'U.last_name',
                'C.clogo', 'I.status', 'C.fname', 'C.lname', 'C.phone', 'C.company',
                'C.address'
            ])
            ->from('transactions T')
            ->innerJoin('customers C', 'T.customer_id = C.id')
            ->innerJoin('user U', 'T.user_id = U.id')
            ->innerJoin('invoices I', 'T.invoice_id = I.id')
            ->where([
                'T.status' => 'invoice',
                'T.ts_time' => $ts_time
            ])
            ->orderBy('T.id DESC');
        BranchAccess::apply($receiptDetailsQuery, 'I.branch_id', $branchId);
        $receipt_details = $receiptDetailsQuery->one();

        $receiptItemsQuery = (new \yii\db\Query())
            ->select([
                'T.id', 'I.name', 'T.price',
                'T.quantity', 'I.supplier', 'I.vat',
                'I.unit', 'T.ts_time'
            ])
            ->from('items I')
            ->innerJoin('transactions T', 'T.item_id = I.id')
            ->where(
                [
                    'T.ts_time' => $ts_time,
                    'T.status' => 'invoice'
                ]
            );
        BranchAccess::apply($receiptItemsQuery, 'I.branch_id', $branchId);
        $receipt_items = $receiptItemsQuery->all();

        return $this->render('receipt', [
            'receipt_items' => $receipt_items,
            'receipt_details' => $receipt_details,
        ]);
    }
    public function actionRecdetails($rec_time)
    {
        $ts_time = $rec_time;
        $branchId = User::findOne(Yii::$app->user->id)->branch_id;

        $receiptDetailsQuery = (new \yii\db\Query())
            ->select([
                'DISTINCT(T.ts_time) AS pdatetime', 'T.id', 'U.first_name', 'U.last_name',
                'C.clogo', 'I.status', 'C.fname', 'C.lname', 'C.phone', 'C.company',
                'C.address', 'I.invoiceno', 'I.id as inv_id'
            ])
            ->from('transactions T')
            ->innerJoin('customers C', 'T.customer_id = C.id')
            ->innerJoin('user U', 'T.user_id = U.id')
            ->innerJoin('invoices I', 'T.invoice_id = I.id')
            ->where([
                'I.status' => 'PAID',
                'T.ts_time' => $ts_time
            ])
            ->groupBy('T.ts_time')
            ->orderBy('T.id DESC');
        BranchAccess::apply($receiptDetailsQuery, 'I.branch_id', $branchId);
        $receipt_details = $receiptDetailsQuery->one();


        $receiptItemsQuery = (new \yii\db\Query())
            ->select([
                'T.id', 'I.name', 'T.price',
                'T.quantity', 'I.supplier', 'I.vat',
                'I.unit', 'T.ts_time'
            ])
            ->from('items I')
            ->innerJoin('transactions T', 'T.item_id = I.id')
            ->where(
                [
                    'T.ts_time' => $ts_time
                ]
            );
        BranchAccess::apply($receiptItemsQuery, 'I.branch_id', $branchId);
        $receipt_items = $receiptItemsQuery->all();

        $query = (new \yii\db\Query())
            ->from('transactions')
            ->where(['ts_time' => $ts_time]);
        $modelsumt = $query->sum('price * quantity');

        $station = User::findOne(Yii::$app->user->id)->branch;

        return $this->render('receipt_final', [
            'receipt_items' => $receipt_items,
            'receipt_details' => $receipt_details,
            'station' => $station,
            'modelsumt' => $modelsumt
        ]);
    }

    public function actionPaymodal($id)
    {

        $invoice = Invoices::findOne($id);
        $branchId = User::findOne(Yii::$app->user->id)->branch_id;
        $workflowQuery = Workflow::find()->where(['workflow_code' => WorkflowConstant::PARTIAL_PAYMENT]);
        BranchAccess::apply($workflowQuery, 'branch_id', $branchId);
        $payPartial = $workflowQuery->count();
        

        $model = new PaymentTransactions();
        $remain_amount = 0;
        if ($model->load(Yii::$app->request->post())) {
            
            $amount_paid = $invoice->amount;
            $paidStatus = 'PAID';
            
            
            if($payPartial){
                if ($model->status == 'Partial') {
                    $paidStatus = 'PAID PARTIAL';
    
                    $query = (new \yii\db\Query())
                        ->from('payment_transactions')
                        ->where(['invoice_id' => $id]);
                    $totalPaid = $query->sum('amount_paid');
    
                    $remain_amount = $invoice->amount - ($totalPaid + $model->amount_paid);
            }
                if ($invoice->status == "PARTIAL PAID" && $model->status == "Full"){
    
                    $query3 = (new \yii\db\Query())
                        ->from('payment_transactions')
                        ->where(['invoice_id' => $id]);
                    $totalPaid3 = $query3->sum('amount_paid');
    
                    $amount_paid = $invoice->amount - $totalPaid3;
            }
            }

            $payment =  new PaymentTransactions();
            $payment->amount_paid = $amount_paid;
            $payment->amount_remain = $remain_amount;
            $payment->initial_amount = $invoice->amount;
            $payment->paid_through = $model->paid_through;
            $payment->account_no = "NONE";
            $payment->paid_by = $invoice->customer_id;
            $payment->received_by = Yii::$app->user->id;
            $payment->invoice_id = $invoice->id;
            $payment->paid_date = date('Y-m-d h:i:s');
            $payment->created_by = Yii::$app->user->id;
            $payment->created_at = date('Y-m-d h:i:s');

            $payment->save(false);

            $query2 = (new \yii\db\Query())
                ->from('payment_transactions')
                ->where(['invoice_id' => $id]);
            $totalPaid2 = $query2->sum('amount_paid');

            if ($totalPaid2 >= $invoice->amount) {
                $paidStatus = 'PAID';
            }

            $connection = \Yii::$app->db;

            $connection->createCommand(
                "UPDATE invoices SET 
                status = '" . $paidStatus . "'
                WHERE id = '" . $id . "'"
            )
                ->execute();

            $receiptDetailsQuery = (new \yii\db\Query())
                ->select([
                    'T.ts_time',
                    'T.ts_time AS pdatetime',
                    'U.first_name', 'U.last_name', 'C.clogo',
                    'I.status', 'C.fname', 'C.lname', 'C.phone',
                    'C.company', 'C.address', 'I.invoiceno', 'I.id as inv_id'
                ])
                ->from('transactions T')
                ->innerJoin('customers C', 'T.customer_id = C.id')
                ->innerJoin('user U', 'T.user_id = U.id')
                ->innerJoin('invoices I', 'T.invoice_id = I.id')
                ->where([
                    'T.status' => 'invoice',
                    'T.invoice_id' => $id
                ])
                ->groupBy(['T.id','T.ts_time','U.first_name', 'U.last_name', 'C.clogo','I.status', 'C.fname', 'C.lname', 'C.phone','C.company', 'C.address', 'I.invoiceno', 'I.id'])
                ->orderBy('T.id DESC');
            BranchAccess::apply($receiptDetailsQuery, 'I.branch_id', $branchId);
            $receipt_details = $receiptDetailsQuery->one();

            $station = $invoice ? Branch::findOne($invoice->branch_id) : User::findOne(Yii::$app->user->id)->branch;

            $query = (new \yii\db\Query())->from('transactions')->where(['invoice_id' => $id]);
            $modelsumt = $query->sum('price * quantity');


            $receiptItemsQuery = (new \yii\db\Query())
                ->select([
                    'T.id', 'I.name', 'T.price',
                    'T.quantity', 'I.supplier', 'I.vat',
                    'I.unit', 'T.ts_time'
                ])
                ->from('items I')
                ->innerJoin('transactions T', 'T.item_id = I.id')
                ->where(
                    [
                        'T.invoice_id' => $id
                    ]
                );
            BranchAccess::apply($receiptItemsQuery, 'I.branch_id', $branchId);
            $receipt_items = $receiptItemsQuery->all();

            return $this->render('receipt_final', [
                'receipt_items' => $receipt_items,
                'receipt_details' => $receipt_details,
                'station' => $station,
                'modelsumt' =>  $modelsumt
            ]);
        }
        
        return $this->renderAjax('//invoices/pay_invoice', [
            'model' => $model,
            'payPartial' =>  $payPartial
        ]);
    }


    public function actionPayfull($id)
    {

        $invoice = Invoices::findOne($id);
        $branchId = User::findOne(Yii::$app->user->id)->branch_id;

          
            $payment =  new PaymentTransactions();
            $payment->amount_paid = $invoice->amount;
            $payment->amount_remain =0;
            $payment->initial_amount = $invoice->amount;
            $payment->paid_through = "CASH";
            $payment->account_no = "NONE";
            $payment->paid_by = $invoice->customer_id;
            $payment->received_by = Yii::$app->user->id;
            $payment->invoice_id = $invoice->id;
            $payment->paid_date = date('Y-m-d h:i:s');
            $payment->created_by = Yii::$app->user->id;
            $payment->created_at = date('Y-m-d h:i:s');

            $payment->save(false);

            $connection = \Yii::$app->db;

            $connection->createCommand("UPDATE invoices SET status = 'PAID' WHERE id = '" . $id . "'")->execute();

            $receiptDetailsQuery = (new \yii\db\Query())
                ->select([
                    'T.ts_time',
                    'T.ts_time AS pdatetime',
                    'U.first_name', 'U.last_name', 'C.clogo',
                    'I.status', 'C.fname', 'C.lname', 'C.phone',
                    'C.company', 'C.address', 'I.invoiceno', 'I.id as inv_id'
                ])
                ->from('transactions T')
                ->innerJoin('customers C', 'T.customer_id = C.id')
                ->innerJoin('user U', 'T.user_id = U.id')
                ->innerJoin('invoices I', 'T.invoice_id = I.id')
                ->where([
                    'T.status' => 'invoice',
                    'T.invoice_id' => $id
                ])
                ->groupBy(['T.id','T.ts_time','U.first_name', 'U.last_name', 'C.clogo','I.status', 'C.fname', 'C.lname', 'C.phone','C.company', 'C.address', 'I.invoiceno', 'I.id'])
                ->orderBy('T.id DESC');
            BranchAccess::apply($receiptDetailsQuery, 'I.branch_id', $branchId);
            $receipt_details = $receiptDetailsQuery->one();

            $station = $invoice ? Branch::findOne($invoice->branch_id) : User::findOne(Yii::$app->user->id)->branch;

            $query = (new \yii\db\Query())->from('transactions')->where(['invoice_id' => $id]);
            $modelsumt = $query->sum('price * quantity');


            $receiptItemsQuery = (new \yii\db\Query())
                ->select([
                    'T.id', 'I.name', 'T.price',
                    'T.quantity', 'I.supplier', 'I.vat',
                    'I.unit', 'T.ts_time'
                ])
                ->from('items I')
                ->innerJoin('transactions T', 'T.item_id = I.id')
                ->where(
                    [
                        'T.invoice_id' => $id
                    ]
                );
            BranchAccess::apply($receiptItemsQuery, 'I.branch_id', $branchId);
            $receipt_items = $receiptItemsQuery->all();

            return $this->render('receipt_final', [
                'receipt_items' => $receipt_items,
                'receipt_details' => $receipt_details,
                'station' => $station,
                'modelsumt' =>  $modelsumt
            ]);
     
    }


    public function actionPayinvoice($id)
    {
        $branchId = User::findOne(Yii::$app->user->id)->branch_id;

        $connection = \Yii::$app->db;

        $connection->createCommand(
            "UPDATE invoices 
            SET 
            status = 'PAID' 
            WHERE id = '" . $id . "'"
        )->execute();

        $receiptDetailsQuery = (new \yii\db\Query())
        ->select([
            'DISTINCT(T.ts_time) AS pdatetime', 'T.id', 'U.first_name', 'U.last_name',
            'C.clogo', 'I.status', 'C.fname', 'C.lname', 'C.phone', 'C.company',
            'C.address', 'I.invoiceno', 'I.id as inv_id'
        ])
        ->from('transactions T')
        ->innerJoin('customers C', 'T.customer_id = C.id')
        ->innerJoin('user U', 'T.user_id = U.id')
        ->innerJoin('invoices I', 'T.invoice_id = I.id')
        ->where([
            'I.status' => 'PAID',
            'T.invoice_id' => $id
        ])
        ->groupBy('T.ts_time')
        ->orderBy('T.id DESC');
        BranchAccess::apply($receiptDetailsQuery, 'I.branch_id', $branchId);
        $receipt_details = $receiptDetailsQuery->one();

        $invoice = Invoices::findOne($id);
        $station = $invoice ? Branch::findOne($invoice->branch_id) : User::findOne(Yii::$app->user->id)->branch;

        $query = (new \yii\db\Query())
        ->from('transactions')
        ->where(['invoice_id' => $id]);
        $modelsumt = $query->sum('price * quantity');


        $receiptItemsQuery = (new \yii\db\Query())
        ->select([
            'T.id', 'I.name', 'T.price',
            'T.quantity', 'I.supplier', 'I.vat',
            'I.unit', 'T.ts_time'
        ])
        ->from('items I')
        ->innerJoin('transactions T', 'T.item_id = I.id')
        ->where(
            [
                'T.invoice_id' => $id
            ]
        );
        BranchAccess::apply($receiptItemsQuery, 'I.branch_id', $branchId);
        $receipt_items = $receiptItemsQuery->all();

        return $this->render('receipt_final', [
            'receipt_items' => $receipt_items,
            'receipt_details' => $receipt_details,
            'station' => $station,
            'modelsumt' =>  $modelsumt
        ]);
    }

    public function actionCancelinvoice($id)
    {
        $connection = \Yii::$app->db;

        $connection->createCommand(
            "UPDATE invoices 
            SET 
            status = 'CANCELLED' 
            WHERE id = '" . $id . "'"
        )->execute();
        return $this->redirect(['/invoices/index']);
    }

    public function actionCdetails($id)
    {
        $user = Yii::$app->user->identity;
        $customerQuery = Customers::find()->where(['id' => $id]);
        BranchAccess::apply($customerQuery, 'branch_id', $user->branch_id);
        $customer_d = $customerQuery->one();
        if (!$customer_d) {
            Yii::$app->response->statusCode = 404;
            return 'Customer not found.';
        }
?>
        <table class="table table-bordered table-striped">

            <tr>
                <td colspan="2">
                    <center>
                        <?php
                        if (!file_exists('@web/uploads/' . $customer_d['clogo'])) {
                        ?>
                            <img src="<?= Yii::getAlias('@web') . '/uploads/pos_customer_logo.png'; ?>" style="width:100px; height:50px;">
                        <?php
                        } else {
                        ?>
                            <img src="<?= Yii::getAlias('@web') . '/uploads/' . $customer_d['clogo']; ?>" style="width:100px; height:50px;">
                        <?php
                        }
                        ?>
                    </center>
                </td>
            </tr>
            <tr>
                <th>Full Name</th>
                <td><?= $customer_d['fname'] . " " . $customer_d['lname']; ?></td>
            </tr>
            <tr>
                <th>Company</th>
                <td><?= $customer_d['company']; ?></td>
            </tr>
        </table>
<?php
    }
    public function actionSales()
    {
        $userid = (int) Yii::$app->user->id;
        $user = Yii::$app->user->identity;
        $branchId = $user->branch_id;
        $model = new Items();
        $modelt = new Transactions();

        if (Yii::$app->request->post('hasEditable')) {
            $out = ['output' => '', 'message' => ''];
            // instantiate your book model for saving
            \Yii::$app->response->format = \yii\web\Response::FORMAT_JSON;

            //$bookId =
            $bookId = Yii::$app->request->post('editableKey');

            // $bookId = 195;
            $modeltt = Transactions::find()
                ->where(['id' => $bookId, 'user_id' => $userid, 'status' => 'unsold'])
                ->one();

            // store a default json response as desired by editable
            //  $out = Json::encode(['output'=>'', 'message'=>'']);

            // fetch the first entry in posted data (there should only be one entry
            // anyway in this array for an editable submission)
            // - $posted is the posted data for Book without any indexes
            // - $post is the converted array for single model validation

            $postedRows = Yii::$app->request->post('Transactions', []);
            $posted = is_array($postedRows) ? reset($postedRows) : null;
            if (!$modeltt || !is_array($posted)) {
                return ['output' => '', 'message' => 'The cart item could not be found. Refresh the sales page and try again.'];
            }
            $post = ['Transactions' => $posted];
            // load model like any single model validation
            // if ($modeltt->load($post)) {
            if ($modeltt->load($post)) {
                //  $modeltt->save(false);
                if (isset($posted['quantity'])) {
                    $quantity = filter_var($posted['quantity'], FILTER_VALIDATE_INT);
                    $availableQuantity = (int) QuantityTotal::find()
                        ->where(['item_id' => $modeltt->item_id])
                        ->sum('quantity_t');

                    if ($quantity === false || $quantity < 1) {
                        $out['message'] = 'Quantity must be a whole number greater than zero.';
                    } elseif ($quantity > $availableQuantity) {
                        $out['message'] = 'Quantity out of stock. Available quantity: ' . $availableQuantity . '.';
                    } else {
                        $modeltt->quantity = $quantity;
                        if (!$modeltt->save(false, ['quantity'])) {
                            return ['output' => '', 'message' => 'The quantity could not be saved. Please try again.'];
                        }
                        $out['output'] = (string) $modeltt->quantity;
                        // custom output to return to be displayed as the editable grid cell
                        // data. Normally this is empty - whereby whatever value is edited by
                        // in the input by user is updated automatically.


                        // specific use case where you need to validate a specific
                        // editable column posted when you have more than one
                        // EditableColumn in the grid view. We evaluate here a
                        // check to see if buy_amount was posted for the Book model

                        // similarly you can check if the name attribute was posted as well
                        // if (isset($posted['name'])) {
                        // $output = ''; // process as you need
                        // }
                        //$out = json_encodeJSON(['output'=>'OK','message'=> 'ok']);
                        //echo $out;
                    }
                }


                if (isset($posted['price'])) {
                    $priceEdit = trim((string) $posted['price']);
                    if ($priceEdit === '' || !is_numeric($priceEdit) || (float) $priceEdit < 0) {
                        $out['message'] = 'Enter a valid price that is zero or greater.';
                    } else {
                        $modeltt->price = (float) $priceEdit;
                        if (!$modeltt->save(false, ['price'])) {
                            return ['output' => '', 'message' => 'The price could not be saved. Please try again.'];
                        }
                        $out['output'] = (string) $modeltt->price;
                    }
                }
            } else {
                return ['output' => '', 'message' => 'No editable sales value was received.'];
            }

            return $out;
        }
        if ($model->load(Yii::$app->request->post())) {


            $itemQuery = Items::find()->where(['id' => $model->name]);
            BranchAccess::apply($itemQuery, 'branch_id', $branchId);
            $selectedItem = $itemQuery->one();
            $alreadyInCart = Transactions::find()
                ->where(['item_id' => $model->name, 'user_id' => $userid, 'status' => 'unsold'])
                ->exists();

            if (!$selectedItem) {
                Yii::$app->session->setFlash('error', 'No product with that number is available in this branch.');
            } elseif ($alreadyInCart) {
                Yii::$app->session->setFlash('error', 'This product is already in the cart. Change its quantity in the cart instead.');
            } else {
                $cartCustomerQuery = Customers::find()
                    ->select('id')
                    ->orderBy(['id' => SORT_ASC]);
                BranchAccess::apply($cartCustomerQuery, 'branch_id', $branchId);
                $cartCustomerId = $cartCustomerQuery->scalar();
                if (!$cartCustomerId) {
                    Yii::$app->session->setFlash('error', 'Create a customer for this branch before adding products to a sale.');
                } else {
                    $modelt->user_id = $userid;
                    $modelt->trans_date = new \yii\db\Expression('NOW()');
                    $modelt->price = $selectedItem->sprice;
                    $modelt->customer_id = $cartCustomerId;
                    $modelt->item_id = $model->name;
                    $modelt->payment_type = 1;
                    $modelt->quantity = 1;
                    $modelt->status = "unsold";
                    $modelt->ts_time = new \yii\db\Expression('NOW()');
                    $modelt->transaction_no = rand(100, 10000);
                    $modelt->save(false);
                }
            }

            if (Yii::$app->request->isPjax) {
                return $this->renderSalesPage();
            }
            return $this->redirect(['sales', 'show_customer' => '1']);
        } else {
            return $this->renderSalesPage();
        }
    }

    private function renderSalesPage()
    {
        $user = Yii::$app->user->identity;
        $userId = (int) $user->id;
        $branchId = $user->branch_id;
        $customer = new Customers();
        $customerOptions = [];

        $defaultCustomerQuery = Customers::find()->orderBy(['id' => SORT_ASC]);
        BranchAccess::apply($defaultCustomerQuery, 'branch_id', $branchId);
        $defaultCustomer = $defaultCustomerQuery->one();
        if ($defaultCustomer) {
            $customer->id = $defaultCustomer->id;
            $customerName = trim($defaultCustomer->company ?: ($defaultCustomer->fname . ' ' . $defaultCustomer->lname));
            $customerOptions[$defaultCustomer->id] = $customerName ?: 'Customer #' . $defaultCustomer->id;
        }

        $dataProvider = new ActiveDataProvider([
            'query' => Transactions::find()
                ->with(['item'])
                ->where(['status' => 'unsold', 'user_id' => $userId]),
            'pagination' => ['pageSize' => 20],
            'sort' => ['route' => '/items/sales'],
        ]);

        return $this->render('sales', [
            'model' => new Items(),
            'customer' => $customer,
            'customerOptions' => $customerOptions,
            'dataProvider' => $dataProvider,
        ]);
    }

    public function actionSearchSaleItems($q = '', $page = 1)
    {
        Yii::$app->response->format = \yii\web\Response::FORMAT_JSON;
        if (!is_string($q)) {
            return ['results' => [], 'more' => false];
        }
        $q = trim($q);
        if ($q !== '' && mb_strlen($q, 'UTF-8') < 3) {
            return ['results' => [], 'more' => false];
        }

        $user = Yii::$app->user->identity;
        $query = (new \yii\db\Query())
            ->select(['id' => 'i.id', 'text' => 'i.name', 'image' => 'i.image',
                'stock' => new \yii\db\Expression('COALESCE(qt.quantity_t, 0)')])
            ->from(['i' => 'items'])
            ->leftJoin(['qt' => 'quantity_total'], 'qt.item_id = i.id')
            ->orderBy(['i.name' => SORT_ASC]);
        if ($q !== '') {
            $condition = ['or',
                ['like', new \yii\db\Expression('LOWER(i.name)'), mb_strtolower($q, 'UTF-8')],
            ];
            $itemSchema = Yii::$app->db->schema->getTableSchema('items');
            if ($itemSchema !== null && isset($itemSchema->columns['barcode'])) {
                $condition[] = ['i.barcode' => $q];
            }
            $query->andWhere($condition);
        }
        BranchAccess::apply($query, 'i.branch_id', $user->branch_id);
        $page = max(1, min((int) $page, 1000));
        $pageSize = $q === '' ? 5 : 20;
        $rows = $query->offset(($page - 1) * $pageSize)->limit($pageSize + 1)->all();
        $more = count($rows) > $pageSize;
        $results = array_slice($rows, 0, $pageSize);
        $baseUrl = rtrim(Yii::$app->request->baseUrl, '/');
        foreach ($results as &$row) {
            $row['disabled'] = (float) $row['stock'] <= 0;
            if ($row['disabled']) {
                $row['text'] .= ' (Out of stock)';
            }
            $relativePath = is_string($row['image']) ? ltrim($row['image'], '/') : '';
            $validItemImage = preg_match('~^uploads/items/[a-f0-9]+\.(?:png|jpe?g|gif|webp)$~i', $relativePath)
                && is_file(Yii::getAlias('@webroot/' . $relativePath));
            if (!$validItemImage) {
                $relativePath = 'images/no-image.svg';
            }
            $row['image'] = $baseUrl . '/' . $relativePath;
        }
        unset($row);

        return ['results' => $results, 'more' => $more];
    }

    public function actionScanBarcode($code = '')
    {
        Yii::$app->response->format = \yii\web\Response::FORMAT_JSON;
        $itemSchema = Yii::$app->db->schema->getTableSchema('items');
        if ($itemSchema === null || !isset($itemSchema->columns['barcode'])) {
            return ['error' => 'Barcode support is not installed. Run the database migration first.'];
        }
        if (!is_string($code) || trim($code) === '' || strlen(trim($code)) > 40) {
            return ['error' => 'Enter a valid barcode.'];
        }
        $query = (new \yii\db\Query())
            ->select(['id' => 'i.id', 'text' => 'i.name', 'quantity' => 'qt.quantity_t'])
            ->from(['i' => 'items'])
            ->innerJoin(['qt' => 'quantity_total'], 'qt.item_id = i.id')
            ->where(['i.barcode' => trim($code)])
            ->andWhere(['>', 'qt.quantity_t', 0]);
        BranchAccess::apply($query, 'i.branch_id', Yii::$app->user->identity->branch_id);
        $item = $query->one();
        return $item ?: ['error' => 'Barcode not found or item is out of stock in this branch.'];
    }

    public function actionSearchSaleCustomers($q = '', $page = 1)
    {
        Yii::$app->response->format = \yii\web\Response::FORMAT_JSON;
        $q = trim($q);

        $user = Yii::$app->user->identity;
        $query = Customers::find()
            ->select(['id', 'company', 'fname', 'lname']);
        if ($q !== '') {
            $query->andWhere('(company LIKE :query OR fname LIKE :query OR lname LIKE :query)', [':query' => $q . '%']);
        }
        $query
            ->orderBy(['company' => SORT_ASC, 'fname' => SORT_ASC]);
        BranchAccess::apply($query, 'branch_id', $user->branch_id);
        $page = max(1, min((int) $page, 1000));
        $rows = $query->offset(($page - 1) * 20)->limit(21)->asArray()->all();
        $more = count($rows) > 20;
        $results = [];
        foreach (array_slice($rows, 0, 20) as $row) {
            $name = trim($row['company'] ?: ($row['fname'] . ' ' . $row['lname']));
            $results[] = ['id' => $row['id'], 'text' => $name];
        }
        return ['results' => $results, 'more' => $more];
    }
    public function actionTransactions()
    {
        $branchId = User::findOne(Yii::$app->user->id)->branch_id;
        $connection = \Yii::$app->db;
        $params = [];
        $branchScope = BranchAccess::sqlCondition('I.branch_id', $branchId, $params);
        $sql = "SELECT 
        T.id, I.name,I.sprice,T.quantity,I.supplier,
        I.vat,I.unit,T.status,T.ts_time 
        FROM items I,transactions T 
        WHERE I.id = T.item_id 
        AND T.status != 'unsold' 
        AND {$branchScope}";
        $model = $connection->createCommand($sql, $params);
        $provider_itemsa = $model->queryAll();

        $count = sizeof($provider_itemsa);


$dataProvider = new SqlDataProvider([
            'sql' => $sql,
            'params' => $params,
            'totalCount' => $count,
            'pagination' => [
                'pageSize' => 10,
            ],
        ]);

        return $this->render('transactions', [
            'provider_items' => $dataProvider->getModels(), 'provider' => $dataProvider
        ]);
    }
    public function actionProfits()
    {
        $branchId = User::findOne(Yii::$app->user->id)->branch_id;
        $connection = \Yii::$app->db;
        $params = [];
        $branchScope = BranchAccess::sqlCondition('I.branch_id', $branchId, $params);
        $sql = "SELECT T.id, I.name,I.sprice,I.bprice,T.quantity,I.supplier,
        I.vat,I.unit,T.status,T.ts_time FROM items I,transactions T 
        WHERE I.id = T.item_id
        AND {$branchScope}";
        $model = $connection->createCommand($sql, $params);
        $provider_itemsa = $model->queryAll();

        $count = sizeof($provider_itemsa);


        $dataProvider = new SqlDataProvider([
            'sql' => $sql,
            'params' => $params,
            'totalCount' => $count,
            'pagination' => [
                'pageSize' => 10,
            ],
        ]);

        return $this->render('profits', [
            'provider_items' => $dataProvider->getModels(), 'provider' => $dataProvider
        ]);
    }
    public function actionProfitsn()
    {

        $modelt = new Transactions();
        $connection = \Yii::$app->db;
        $branchId = User::findOne(Yii::$app->user->id)->branch_id;
        $itemParams = [];
        $itemBranchScope = BranchAccess::sqlCondition('I.branch_id', $branchId, $itemParams);
        $expenseParams = [];
        $expenseBranchScope = BranchAccess::sqlCondition('branch_id', $branchId, $expenseParams);

        if (isset($_POST['Transactions']['ts_time'])) {

            $sdate = explode(' To ', $_POST['Transactions']['ts_time']);

            $sql1 = "SELECT T.id, I.name,I.bprice,T.price,T.quantity,I.supplier,I.unit,T.status,T.ts_time 
            FROM items I,transactions T,invoices II 
            WHERE I.id = T.item_id  
            AND II.id = T.invoice_id
            AND DATE(T.ts_time) BETWEEN '" . $sdate[0] . "' AND '" . $sdate[1] . "'
            AND II.status='PAID' AND
            {$itemBranchScope}";

            $sql2 = "SELECT ename,etype,edate,amount,company,phone 
            FROM expenditures 
            WHERE 
            edate BETWEEN '" . $sdate[0] . "' AND '" . $sdate[1] . "'
            AND {$expenseBranchScope}";

            $pdate = $_POST['Transactions']['ts_time'];
        } else {
            $date_today = date('Y-m-d');

            $sql1 = "SELECT T.id, I.name,I.bprice,T.price,T.quantity,I.supplier,I.unit,T.status,T.ts_time 
            FROM items I,transactions T,invoices II 
            WHERE I.id = T.item_id
            AND II.id = T.invoice_id
            AND DATE(T.ts_time) = '" . $date_today . "'
            AND II.status='PAID' AND
            {$itemBranchScope}";

            $sql2 = "SELECT ename,etype,edate,amount,company,phone
             FROM expenditures WHERE edate = '" . $date_today . "' 
             AND {$expenseBranchScope}";
            $pdate = 0;
        }
        $model = $connection->createCommand($sql1, $itemParams);
        $provider_trans = $model->queryAll();

        $model2 = $connection->createCommand($sql2, $expenseParams);
        $provider_expend = $model2->queryAll();

        return $this->render('profitsn', [
            'provider_trans' => $provider_trans,
            'model' => $modelt,
            'pdate' => $pdate,
            'provider_expend' => $provider_expend,
        ]);
    }




    public function actionInvoices()
    {
        $branchId = User::findOne(Yii::$app->user->id)->branch_id;
        $connection = \Yii::$app->db;
        $params = [];
        $branchScope = BranchAccess::sqlCondition('I.branch_id', $branchId, $params);
        $sql = "SELECT ts_time,T.item_id AS nitem,
        U.first_name,
        U.last_name,
        C.fname,
        C.lname,C.phone,C.company,T.status,
        SUM(T.price * T.quantity) AS sumin
        FROM items I,user U,transactions T 
        LEFT JOIN customers C ON C.id=T.customer_id  
        WHERE I.id = T.item_id 
        AND T.user_id = U.id 
        AND T.status = 'invoice' 
        AND {$branchScope}
        GROUP BY ('ts_time')";

        $model = $connection->createCommand($sql, $params);
        $provider_itemsa = $model->queryAll();
        $count = sizeof($provider_itemsa);


        $dataProvider = new SqlDataProvider([
            'sql' => $sql,
            'params' => $params,
            'totalCount' => $count,
            'pagination' => [
                'pageSize' => 10,
            ],
        ]);

        return $this->render('invoices', [
            'provider_items' => $dataProvider->getModels(), 'provider' => $dataProvider
        ]);
    }



    public function actionReceipts()
    {
        $branchId = User::findOne(Yii::$app->user->id)->branch_id;
        $connection = \Yii::$app->db;
        $params = [];
        $branchScope = BranchAccess::sqlCondition('I.branch_id', $branchId, $params);
        $sql = "SELECT 
        T.ts_time,C.fname,C.lname,C.phone,C.company,U.first_name,
        U.last_name,V.invoiceno,
        SUM(T.price * T.quantity) AS sumin, COUNT(T.item_id) 
        AS nitem
        FROM items I,invoices V,user U,transactions T
        LEFT JOIN customers C ON C.id=T.customer_id  
        WHERE I.id = T.item_id 
        AND U.id = T.user_id 
        AND V.id = T.invoice_id 
        AND V.status = 'PAID'
        AND {$branchScope}
        GROUP BY T.ts_time";
        $model = $connection->createCommand($sql, $params);
        $provider_itemsa = $model->queryAll();


        $count = sizeof($provider_itemsa);


        $dataProvider = new SqlDataProvider([
            'sql' => $sql,
            'params' => $params,
            'totalCount' => $count,
            'pagination' => [
                'pageSize' => 10,
            ],
        ]);
        return $this->render('receipts', [
            'provider_items' => $dataProvider->getModels(),
            'provider' => $dataProvider,
        ]);
    }

    /**
     * Deletes an existing Items model.
     * If deletion is successful, the browser will be redirected to the 'index' page.
     * @param integer $id
     * @return mixed
     */
    public function actionDelete($id)
    {
        $this->findModel($id)->delete();

        return $this->redirect(['index']);
    }


    public function actionInvoiceprint($id)
    {
        $branchId = User::findOne(Yii::$app->user->id)->branch_id;
        $receiptDetailsQuery = (new \yii\db\Query())
        ->select([
            'DISTINCT(T.ts_time) AS pdatetime', 'T.id', 'U.first_name', 'U.last_name',
            'C.clogo', 'I.status', 'C.fname', 'C.lname', 'C.phone', 'C.company',
            'C.address', 'I.invoiceno', 'I.id as inv_id','I.status'
        ])
        ->from('transactions T')
        ->innerJoin('customers C', 'T.customer_id = C.id')
        ->innerJoin('user U', 'T.user_id = U.id')
        ->innerJoin('invoices I', 'T.invoice_id = I.id')
        ->where([
            'T.invoice_id' => $id
        ])
        ->orderBy('T.id DESC');
        BranchAccess::apply($receiptDetailsQuery, 'I.branch_id', $branchId);
        $receipt_details = $receiptDetailsQuery->one();


        $receiptItemsQuery = (new \yii\db\Query())
        ->select([
            'T.id', 'I.name', 'I.image', 'T.price',
            'T.quantity', 'I.supplier', 'I.vat',
            'I.unit', 'T.ts_time'
        ])
        ->from('items I')
        ->innerJoin('transactions T', 'T.item_id = I.id')
        ->where(
            [
                'T.invoice_id' => $id
            ]
        );
        BranchAccess::apply($receiptItemsQuery, 'I.branch_id', $branchId);
        $receipt_items = $receiptItemsQuery->all();

        $invoice = Invoices::findOne($id);
        $station = $invoice ? Branch::findOne($invoice->branch_id) : User::findOne(Yii::$app->user->id)->branch;
        $content = $this->renderPartial('invoice_print', [
            'receipt_items' => $receipt_items,
            'receipt_details' => $receipt_details,
            'showoftion' => 1,
            'station' => $station
        ]);

        $pdf = new Pdf([
            // set to use core fonts only
            // 'mode' => Pdf::MODE_CORE,
            // A4 paper format
            'format' => Pdf::FORMAT_A4,
            // portrait orientation
            'orientation' => Pdf::ORIENT_PORTRAIT,
            // stream to browser inline
            'destination' => Pdf::DEST_BROWSER,
            // your html content input
            'content' => $content,
            // format content from your own css file if needed or use the
            // enhanced bootstrap css built by Krajee for mPDF formatting

            //'cssFile' => '@webroot/css/bootstrap.css',
            'cssFile' => '@webroot/css/style2.css',
            // any css to be embedded if required
            'cssInline' => file_get_contents(Yii::getAlias('@webroot/css/sales-pdf.css')),
            // set mPDF properties on the fly
            'options' => ['title' => 'POS INVOICE'],
            // call mPDF methods on the fly
            'methods' => [
                'SetHeader' => ['POS'],
                'SetFooter' => ['{PAGENO}'],
            ]
        ]);

        // return the pdf output as per the destination setting
        return $pdf->render();
    }
    public function actionReceiptprint($id)
    {

        $branchId = User::findOne(Yii::$app->user->id)->branch_id;

        $receiptDetailsQuery = (new \yii\db\Query())
        ->select([
            'T.ts_time AS pdatetime', 'T.id', 'U.first_name', 'U.last_name',
            'C.clogo', 'I.status', 'C.fname', 'C.lname', 'C.phone', 'C.company',
            'C.address', 'I.invoiceno', 'I.id as inv_id'
        ])
        ->from('transactions T')
        ->innerJoin('customers C', 'T.customer_id = C.id')
        ->innerJoin('user U', 'T.user_id = U.id')
        ->innerJoin('invoices I', 'T.invoice_id = I.id')
        ->where([
            'T.invoice_id' => $id
        ])
        ->groupBy(['T.id','T.ts_time', 'T.ts_time', 'T.id', 'U.first_name', 'U.last_name',
        'C.clogo', 'I.status', 'C.fname', 'C.lname', 'C.phone', 'C.company',
        'C.address', 'I.invoiceno', 'I.id'])
        ->orderBy('T.id DESC');
        BranchAccess::apply($receiptDetailsQuery, 'I.branch_id', $branchId);
        $receipt_details = $receiptDetailsQuery->one();

        $query = (new \yii\db\Query())->from('transactions')
        ->where(['invoice_id' => $id]);
        $modelsumt = $query->sum('price * quantity');

        $receiptItemsQuery = (new \yii\db\Query())
        ->select([
            'T.id', 'I.name', 'T.price',
            'T.quantity', 'I.supplier', 'I.vat',
            'I.unit', 'T.ts_time'
        ])
        ->from('items I')
        ->innerJoin('transactions T', 'T.item_id = I.id')
        ->where(
            [
                'T.invoice_id' => $id
            ]
        );
        BranchAccess::apply($receiptItemsQuery, 'I.branch_id', $branchId);
        $receipt_items = $receiptItemsQuery->all();

        $invoice = Invoices::findOne($id);
        $station = $invoice ? Branch::findOne($invoice->branch_id) : User::findOne(Yii::$app->user->id)->branch;


        // $pdf = Yii::$app->pdf;
        //$pdf->content = $this->renderPartial('receipt', [
        $content = $this->renderPartial('receipt_final', [
            'pdfPrint' => true,
            'receipt_items' => $receipt_items,
            'receipt_details' => $receipt_details,
            'station' => $station,
            'modelsumt' => $modelsumt,
            'showoftion' => 1,
        ]);

        $pdf = new Pdf([
            // set to use core fonts only
            'mode' => Pdf::MODE_UTF8,
            // A4 paper format
            'format' => Pdf::FORMAT_A4,
            // portrait orientation
            'orientation' => Pdf::ORIENT_PORTRAIT,
            // stream to browser inline
            'destination' => Pdf::DEST_BROWSER,
            // your html content input
            'content' => $content,
            // format content from your own css file if needed or use the
            // enhanced bootstrap css built by Krajee for mPDF formatting


            // 'cssFile' => '@webroot/css/bootstrap.min.css',
            'cssFile' => ['@webroot/css/style.css', '@webroot/css/receipt-layout.css'],
            // any css to be embedded if required
            'cssInline' => file_get_contents(Yii::getAlias('@webroot/css/sales-pdf.css')),
            // set mPDF properties on the fly
            'options' => ['title' => 'POS RECEIPT'],
            // call mPDF methods on the fly
            'methods' => [
                'SetHeader' => ['POS'],
                'SetFooter' => ['{PAGENO}'],
            ]
        ]);

        // return the pdf output as per the destination setting
        return $pdf->render();
    }

    /**
     * Finds the Items model based on its primary key value.
     * If the model is not found, a 404 HTTP exception will be thrown.
     * @param integer $id
     * @return Items the loaded model
     * @throws NotFoundHttpException if the model cannot be found
     */
    protected function findModel($id)
    {
        if (($model = Items::findOne($id)) !== null) {
            return $model;
        } else {
            throw new NotFoundHttpException('The requested page does not exist.');
        }
    }
}
