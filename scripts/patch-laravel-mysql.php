<?php

// Laravel 11 loads its own database defaults before merging the app configuration.
$path = __DIR__.'/../vendor/laravel/framework/config/database.php';
$config = file_get_contents($path);
if ($config === false) {
    exit(1);
}

$patched = str_replace(
    'PDO::MYSQL_ATTR_SSL_CA =>',
    '(PHP_VERSION_ID >= 80400 ? Pdo\Mysql::ATTR_SSL_CA : PDO::MYSQL_ATTR_SSL_CA) =>',
    $config
);

if ($patched !== $config && file_put_contents($path, $patched) === false) {
    exit(1);
}
