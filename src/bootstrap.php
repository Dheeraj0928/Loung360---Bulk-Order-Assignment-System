<?php

declare(strict_types=1);

date_default_timezone_set('UTC');

spl_autoload_register(function (string $class): void {
    $prefix = 'Loung360\\';
    if (strncmp($class, $prefix, strlen($prefix)) !== 0) {
        return;
    }
    $relative = substr($class, strlen($prefix));
    $path = __DIR__ . '/' . str_replace('\\', '/', $relative) . '.php';
    if (is_file($path)) {
        require $path;
    }
});

// Load config/config.php if present; otherwise fallback to example defaults.
$configFile = __DIR__ . '/../config/config.php';
$exampleFile = __DIR__ . '/../config/config.example.php';

if (is_file($configFile)) {
    $config = require $configFile;
} elseif (is_file($exampleFile)) {
    $config = require $exampleFile;
} else {
    $config = [
        'db' => ['host' => '127.0.0.1', 'port' => 3306, 'name' => 'loung360', 'user' => 'root', 'pass' => '', 'charset' => 'utf8mb4'],
        'app' => ['timezone' => 'UTC', 'env' => 'local'],
    ];
}

if (!empty($config['app']['timezone'])) {
    date_default_timezone_set((string)$config['app']['timezone']);
}

Loung360\Db\Db::init($config['db']);

