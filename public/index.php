<?php

declare(strict_types=1);

require __DIR__ . '/../src/bootstrap.php';

use Loung360\Http\Router;
use Loung360\Http\Response;

$router = new Router();

$router->get('/health', function () {
    return Response::json(['ok' => true, 'service' => 'loung360-assignment', 'time' => gmdate('c')]);
});

$router->get('/orders/unassigned', [Loung360\Http\Controllers\OrderController::class, 'unassigned']);
$router->get('/couriers/available', [Loung360\Http\Controllers\CourierController::class, 'available']);
$router->post('/assignments/bulk', [Loung360\Http\Controllers\AssignmentController::class, 'bulkAssign']);
$router->get('/assignments/(?P<run_id>\\d+)', [Loung360\Http\Controllers\AssignmentController::class, 'viewRun']);

$router->dispatch($_SERVER['REQUEST_METHOD'] ?? 'GET', $_SERVER['REQUEST_URI'] ?? '/');

