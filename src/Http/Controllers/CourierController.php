<?php

declare(strict_types=1);

namespace Loung360\Http\Controllers;

use Loung360\Db\Db;
use Loung360\Http\Request;
use Loung360\Http\Response;

final class CourierController
{
    /**
     * GET /couriers/available?location=...&limit=100&cursor=0
     * @param array<string,string> $params
     */
    public function available(array $params = []): void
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

        $bind = [':cursor' => $cursor, ':limit' => $limit];

        if ($location !== null) {
            $sql = "SELECT c.id, c.name, c.daily_capacity, c.current_assigned_count,
                           GREATEST(c.daily_capacity - c.current_assigned_count, 0) AS remaining_capacity
                    FROM couriers c
                    INNER JOIN courier_locations cl ON cl.courier_id = c.id AND cl.location = :location
                    WHERE c.is_active = 1
                      AND c.id > :cursor
                      AND c.current_assigned_count < c.daily_capacity
                    ORDER BY c.id ASC
                    LIMIT :limit";
            $bind[':location'] = $location;
        } else {
            $sql = "SELECT c.id, c.name, c.daily_capacity, c.current_assigned_count,
                           GREATEST(c.daily_capacity - c.current_assigned_count, 0) AS remaining_capacity
                    FROM couriers c
                    WHERE c.is_active = 1
                      AND c.id > :cursor
                      AND c.current_assigned_count < c.daily_capacity
                    ORDER BY c.id ASC
                    LIMIT :limit";
        }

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
            $nextCursor = (int)$last['id'];
        }

        Response::json([
            'data' => $rows,
            'next_cursor' => $nextCursor,
            'limit' => $limit,
        ]);
    }
}

