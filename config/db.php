<?php

$localConfig = __DIR__ . '/db-local.php';
if (is_file($localConfig)) {
    $config = require $localConfig;
    if (!is_array($config)) {
        throw new \RuntimeException('config/db-local.php must return a database configuration array.');
    }

} else {
    $dsn = getenv('DB_DSN');
    $username = getenv('DB_USERNAME');
    $password = getenv('DB_PASSWORD');
    if ($dsn === false || $username === false || $password === false) {
        throw new \RuntimeException('Configure config/db-local.php or set DB_DSN, DB_USERNAME, and DB_PASSWORD.');
    }

    $config = [
        'class' => yii\db\Connection::class,
        'dsn' => $dsn,
        'username' => $username,
        'password' => $password,
        'charset' => getenv('DB_CHARSET') ?: 'utf8',
    ];
}

$previousAfterOpen = $config['on afterOpen'] ?? null;
$config['on afterOpen'] = static function ($event) use ($previousAfterOpen) {
    if ($previousAfterOpen !== null) {
        call_user_func($previousAfterOpen, $event);
    }
    $db = $event->sender;
    if ($db->driverName === 'mysql') {
        // Tanzania uses UTC+03:00 year-round; no MySQL timezone tables required.
        $db->createCommand("SET time_zone = '+03:00'")->execute();
    }
};

return $config;
