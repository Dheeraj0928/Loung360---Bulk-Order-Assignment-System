<?php

declare(strict_types=1);

namespace Loung360\Http\Controllers;

use Loung360\Db\Db;
use Loung360\Http\Request;
use Loung360\Http\Response;

final class OrderController
{
    /**
     * GET /orders/unassigned?limit=100&cursor=0&location=...
     * @param array<string,string> $params
     */
    public function unassigned(array $params = []): void
    {
        $q = Request::query();

        $limit = isset($q['limit']) ? (int)$q['limit'] : 100;
        $limit = max(1, min(1000, $limit));

        $cursor = isset($q['cursor']) ? (int)$q['cursor'] : 0;
        $cursor = max(0, $cursor);

        $location = isset($q['location']) ? trim((string)$q['location']) : null;
        if ($location === '') {
            $location = null;
        }

        $pdo = Db::pdo();

        $where = "status IN ('NEW','UNASSIGNED') AND order_id > :cursor";
        $bind = [':cursor' => $cursor, ':limit' => $limit];

        if ($location !== null) {
            $where .= " AND delivery_location = :location";
            $bind[':location'] = $location;
        }

        $sql = "SELECT order_id, order_date, delivery_location, order_value, status
                FROM orders
                WHERE {$where}
                ORDER BY order_id ASC
                LIMIT :limit";

        $stmt = $pdo->prepare($sql);
        foreach ($bind as $k => $v) {
            if ($k === ':limit' || $k === ':cursor') {
                $stmt->bindValue($k, (int)$v, \PDO::PARAM_INT);
            } else {
                $stmt->bindValue($k, (string)$v, \PDO::PARAM_STR);
            }
        }
        $stmt->execute();
        $rows = $stmt->fetchAll();

        $nextCursor = null;
        if (!empty($rows)) {
            $last = $rows[count($rows) - 1];
            $nextCursor = (int)$last['order_id'];
        }

        Response::json([
            'data' => $rows,
            'next_cursor' => $nextCursor,
            'limit' => $limit,
        ]);
    }
}

