<?php

$config = require __DIR__ . '/config.php';

try {

    $pdo = new PDO(
        $config['dsn'],
        $config['db_user'],
        $config['db_password']
    );

    $pdo->setAttribute(
        PDO::ATTR_ERRMODE,
        PDO::ERRMODE_EXCEPTION
    );

    $pdo->setAttribute(
        PDO::ATTR_DEFAULT_FETCH_MODE,
        PDO::FETCH_ASSOC
    );

    $pdo->setAttribute(
        PDO::ATTR_EMULATE_PREPARES,
        false
    );

    $pdo->exec("SET time_zone = '+08:00'");

} catch (PDOException $e) {

    exit("Database connection failed.");

}

date_default_timezone_set('Asia/Kuala_Lumpur');