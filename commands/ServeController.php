<?php

namespace app\commands;

use Yii;
use yii\helpers\Console;

class ServeController extends \yii\console\controllers\ServeController
{
    public function actionIndex($address = 'localhost')
    {
        $documentRoot = Yii::getAlias($this->docroot);
        $router = $this->router !== null ? Yii::getAlias($this->router) : null;

        if (strpos($address, ':') === false) {
            $address .= ':' . $this->port;
        }

        if (!is_dir($documentRoot)) {
            $this->stdout("Document root \"{$documentRoot}\" does not exist.\n", Console::FG_RED);
            return self::EXIT_CODE_NO_DOCUMENT_ROOT;
        }

        if ($this->isAddressTaken($address)) {
            $this->stdout("http://{$address} is already in use.\n", Console::FG_RED);
            return self::EXIT_CODE_ADDRESS_TAKEN_BY_ANOTHER_PROCESS;
        }

        if ($router !== null && !file_exists($router)) {
            $this->stdout("Routing file \"{$router}\" does not exist.\n", Console::FG_RED);
            return self::EXIT_CODE_NO_ROUTING_FILE;
        }

        $this->stdout("Server started on http://{$address}/\n");
        $this->stdout("Document root is \"{$documentRoot}\"\n");
        if ($router !== null) {
            $this->stdout("Routing file is \"{$router}\"\n");
        }
        $this->stdout("Quit the server with CTRL-C or COMMAND-C.\n");

        $command = escapeshellarg(PHP_BINARY)
            . ' -d upload_max_filesize=128M'
            . ' -d post_max_size=256M'
            . ' -d max_execution_time=300'
            . ' -d max_input_time=300'
            . ' -d memory_limit=256M'
            . ' -d display_errors=Off'
            . ' -S ' . escapeshellarg($address)
            . ' -t ' . escapeshellarg($documentRoot);
        if ($router !== null) {
            $command .= ' ' . escapeshellarg($router);
        }

        passthru($command, $exitCode);

        return $exitCode;
    }
}
