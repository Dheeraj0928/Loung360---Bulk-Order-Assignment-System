<?php
/**
 * Copy this file to config/config.php and edit for your environment.
 * (Dotfiles like .env are blocked in this environment, so we use a config file.)
 */

return [
    'db' => [
        'host' => '127.0.0.1',
        'port' => 3306,
        'name' => 'loung360',
        'user' => 'root',
        'pass' => '',
        'charset' => 'utf8mb4',
    ],
    'app' => [
        'timezone' => 'UTC',
        'env' => 'local',
    ],
];

