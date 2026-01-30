<?php

declare(strict_types=1);

namespace Loung360\Services;

use Loung360\Db\Db;
use PDO;

final class AssignmentService
{
    /**
     * @return array{
     *   run_id:int,
     *   status:string,
     *   assigned_count:int,
     *   unassigned_count:int,
     *   assignments:array<int,array{order_id:int,courier_id:int,location:string}>,
     *   failures:array<int,array{order_id:int,reason_code:string,message:?string}>
     * }
     */
    public function bulkAssign(int $limit, ?string $locationFilter, ?string $requestedBy): array
    {
        $limit = max(1, min(5000, $limit));

        $pdo = Db::pdo();
        $pdo->beginTransaction();

        $runId = $this->createRun($pdo, $requestedBy, $locationFilter, $limit);

        try {
            $orders = $this->lockCandidateOrders($pdo, $limit, $locationFilter);

            if (empty($orders)) {
                $this->completeRun($pdo, $runId, 'COMPLETED', 0, 0, null);
                $pdo->commit();
                return [
                    'run_id' => $runId,
                    'status' => 'COMPLETED',
                    'assigned_count' => 0,
                    'unassigned_count' => 0,
                    'assignments' => [],
                    'failures' => [],
                ];
            }

            $locations = [];
            foreach ($orders as $o) {
                $locations[$o['delivery_location']] = true;
            }
            $locations = array_keys($locations);

            $couriersByLocation = $this->loadEligibleCouriersByLocation($pdo, $locations);

            // Assign orders in memory
            $assignments = [];
            $failures = [];

            // Track remaining capacity in-memory (consistent with locked courier rows)
            $remaining = []; // courier_id => remaining
            foreach ($couriersByLocation as $loc => $list) {
                foreach ($list as $c) {
                    $cid = (int)$c['id'];
                    if (!array_key_exists($cid, $remaining)) {
                        $remaining[$cid] = max(0, (int)$c['daily_capacity'] - (int)$c['current_assigned_count']);
                    }
                }
            }

            // Round-robin per location (stable fairness)
            $rrIndex = []; // location => index
            foreach ($orders as $o) {
                $oid = (int)$o['order_id'];
                $loc = (string)$o['delivery_location'];
                $eligible = $couriersByLocation[$loc] ?? [];

                if (empty($eligible)) {
                    $failures[] = ['order_id' => $oid, 'reason_code' => 'NO_COURIER', 'message' => 'No courier services this location'];
                    continue;
                }

                $start = $rrIndex[$loc] ?? 0;
                $n = count($eligible);
                $picked = null;

                for ($i = 0; $i < $n; $i++) {
                    $idx = ($start + $i) % $n;
                    $cid = (int)$eligible[$idx]['id'];
                    if (($remaining[$cid] ?? 0) > 0) {
                        $picked = $cid;
                        $rrIndex[$loc] = ($idx + 1) % $n;
                        break;
                    }
                }

                if ($picked === null) {
                    $failures[] = ['order_id' => $oid, 'reason_code' => 'CAPACITY_EXHAUSTED', 'message' => 'No remaining capacity for eligible couriers'];
                    continue;
                }

                $remaining[$picked] -= 1;
                $assignments[] = ['order_id' => $oid, 'courier_id' => $picked, 'location' => $loc];
            }

            // Persist results (assignments + failures) + update counts/statuses
            $this->persistAssignments($pdo, $runId, $assignments);
            $this->persistFailures($pdo, $runId, $failures);
            $this->updateOrderStatuses($pdo, $assignments, $failures);
            $this->updateCourierCounts($pdo, $assignments);

            $assignedCount = count($assignments);
            $unassignedCount = count($failures);
            $this->completeRun($pdo, $runId, 'COMPLETED', $assignedCount, $unassignedCount, null);

            $pdo->commit();

            return [
                'run_id' => $runId,
                'status' => 'COMPLETED',
                'assigned_count' => $assignedCount,
                'unassigned_count' => $unassignedCount,
                'assignments' => $assignments,
                'failures' => $failures,
            ];
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }

            // Best-effort update run status (outside transaction)
            try {
                $pdo2 = Db::pdo();
                $stmt = $pdo2->prepare("UPDATE assignment_runs SET status='FAILED', error_message=:m, completed_at=NOW() WHERE run_id=:id");
                $stmt->execute([':m' => mb_substr($e->getMessage(), 0, 1000), ':id' => $runId]);
            } catch (\Throwable) {
                // ignore
            }

            throw $e;
        }
    }

    private function createRun(PDO $pdo, ?string $requestedBy, ?string $locationFilter, int $limit): int
    {
        $stmt = $pdo->prepare(
            "INSERT INTO assignment_runs (requested_by, location_filter, requested_limit, status)
             VALUES (:rb, :lf, :rl, 'RUNNING')"
        );
        $stmt->execute([
            ':rb' => $requestedBy,
            ':lf' => $locationFilter,
            ':rl' => $limit,
        ]);
        return (int)$pdo->lastInsertId();
    }

    /**
     * Lock orders so concurrent runs don't pick the same orders.
     * @return array<int,array{order_id:int,delivery_location:string}>
     */
    private function lockCandidateOrders(PDO $pdo, int $limit, ?string $locationFilter): array
    {
        $where = "status IN ('NEW','UNASSIGNED')";
        $bind = [':limit' => $limit];
        if ($locationFilter !== null) {
            $where .= " AND delivery_location = :loc";
            $bind[':loc'] = $locationFilter;
        }

        // MySQL 8 supports SKIP LOCKED
        $sql = "SELECT order_id, delivery_location
                FROM orders
                WHERE {$where}
                ORDER BY order_date ASC, order_id ASC
                LIMIT :limit
                FOR UPDATE SKIP LOCKED";

        $stmt = $pdo->prepare($sql);
        $stmt->bindValue(':limit', $limit, \PDO::PARAM_INT);
        if (isset($bind[':loc'])) {
            $stmt->bindValue(':loc', (string)$bind[':loc'], \PDO::PARAM_STR);
        }
        $stmt->execute();
        /** @var array<int,array{order_id:int,delivery_location:string}> $rows */
        $rows = $stmt->fetchAll();
        return $rows;
    }

    /**
     * Loads eligible couriers for given locations and locks courier rows to prevent over-assignment.
     * @param array<int,string> $locations
     * @return array<string,array<int,array{id:int,daily_capacity:int,current_assigned_count:int}>>
     */
    private function loadEligibleCouriersByLocation(PDO $pdo, array $locations): array
    {
        if (empty($locations)) {
            return [];
        }

        // Build IN (...) placeholders
        $ph = [];
        $bind = [];
        foreach ($locations as $i => $loc) {
            $k = ":l{$i}";
            $ph[] = $k;
            $bind[$k] = $loc;
        }

        // Step 1: determine eligible courier ids and lock them
        $sqlIds = "SELECT DISTINCT c.id
                   FROM couriers c
                   INNER JOIN courier_locations cl ON cl.courier_id = c.id
                   WHERE c.is_active = 1
                     AND c.current_assigned_count < c.daily_capacity
                     AND cl.location IN (" . implode(',', $ph) . ")
                   FOR UPDATE";
        $stmt = $pdo->prepare($sqlIds);
        foreach ($bind as $k => $v) {
            $stmt->bindValue($k, (string)$v, \PDO::PARAM_STR);
        }
        $stmt->execute();
        $ids = array_map(static fn($r) => (int)$r['id'], $stmt->fetchAll());

        if (empty($ids)) {
            return [];
        }

        // Step 2: fetch courier details and location mapping (no extra locking needed; rows already locked)
        $idPh = [];
        $idBind = [];
        foreach ($ids as $i => $id) {
            $k = ":c{$i}";
            $idPh[] = $k;
            $idBind[$k] = $id;
        }

        $sql = "SELECT c.id, c.daily_capacity, c.current_assigned_count, cl.location
                FROM couriers c
                INNER JOIN courier_locations cl ON cl.courier_id = c.id
                WHERE c.id IN (" . implode(',', $idPh) . ")
                  AND cl.location IN (" . implode(',', $ph) . ")
                ORDER BY cl.location ASC, c.current_assigned_count ASC, c.id ASC";

        $stmt2 = $pdo->prepare($sql);
        foreach ($idBind as $k => $v) {
            $stmt2->bindValue($k, (int)$v, \PDO::PARAM_INT);
        }
        foreach ($bind as $k => $v) {
            $stmt2->bindValue($k, (string)$v, \PDO::PARAM_STR);
        }
        $stmt2->execute();
        $rows = $stmt2->fetchAll();

        $byLoc = [];
        foreach ($rows as $r) {
            $loc = (string)$r['location'];
            $byLoc[$loc] ??= [];
            $byLoc[$loc][] = [
                'id' => (int)$r['id'],
                'daily_capacity' => (int)$r['daily_capacity'],
                'current_assigned_count' => (int)$r['current_assigned_count'],
            ];
        }

        return $byLoc;
    }

    /**
     * @param array<int,array{order_id:int,courier_id:int,location:string}> $assignments
     */
    private function persistAssignments(PDO $pdo, int $runId, array $assignments): void
    {
        if (empty($assignments)) {
            return;
        }

        $values = [];
        $bind = [':run_id' => $runId];
        foreach ($assignments as $i => $a) {
            $values[] = "(:run_id, :o{$i}, :c{$i})";
            $bind[":o{$i}"] = (int)$a['order_id'];
            $bind[":c{$i}"] = (int)$a['courier_id'];
        }

        // Unique(order_id) protects from duplicates; if a duplicate occurs, the transaction will fail and be retried by caller.
        $sql = "INSERT INTO order_assignments (run_id, order_id, courier_id) VALUES " . implode(',', $values);
        $stmt = $pdo->prepare($sql);
        foreach ($bind as $k => $v) {
            $stmt->bindValue($k, (int)$v, \PDO::PARAM_INT);
        }
        $stmt->execute();
    }

    /**
     * @param array<int,array{order_id:int,reason_code:string,message:?string}> $failures
     */
    private function persistFailures(PDO $pdo, int $runId, array $failures): void
    {
        if (empty($failures)) {
            return;
        }

        $values = [];
        $bind = [':run_id' => $runId];
        foreach ($failures as $i => $f) {
            $values[] = "(:run_id, :o{$i}, :rc{$i}, :m{$i})";
            $bind[":o{$i}"] = (int)$f['order_id'];
            $bind[":rc{$i}"] = (string)$f['reason_code'];
            $bind[":m{$i}"] = $f['message'];
        }

        $sql = "INSERT INTO assignment_failures (run_id, order_id, reason_code, message) VALUES " . implode(',', $values);
        $stmt = $pdo->prepare($sql);
        foreach ($bind as $k => $v) {
            if (str_starts_with($k, ':o') || $k === ':run_id') {
                $stmt->bindValue($k, (int)$v, \PDO::PARAM_INT);
            } elseif ($v === null) {
                $stmt->bindValue($k, null, \PDO::PARAM_NULL);
            } else {
                $stmt->bindValue($k, (string)$v, \PDO::PARAM_STR);
            }
        }
        $stmt->execute();
    }

    /**
     * @param array<int,array{order_id:int,courier_id:int,location:string}> $assignments
     * @param array<int,array{order_id:int,reason_code:string,message:?string}> $failures
     */
    private function updateOrderStatuses(PDO $pdo, array $assignments, array $failures): void
    {
        if (!empty($assignments)) {
            $ids = array_map(static fn($a) => (int)$a['order_id'], $assignments);
            $this->updateOrdersStatusIn($pdo, $ids, 'ASSIGNED');
        }

        if (!empty($failures)) {
            $ids = array_map(static fn($f) => (int)$f['order_id'], $failures);
            $this->updateOrdersStatusIn($pdo, $ids, 'UNASSIGNED');
        }
    }

    /**
     * @param array<int,int> $orderIds
     */
    private function updateOrdersStatusIn(PDO $pdo, array $orderIds, string $status): void
    {
        if (empty($orderIds)) {
            return;
        }

        $ph = [];
        $bind = [':status' => $status];
        foreach ($orderIds as $i => $id) {
            $k = ":o{$i}";
            $ph[] = $k;
            $bind[$k] = $id;
        }

        $sql = "UPDATE orders SET status = :status WHERE order_id IN (" . implode(',', $ph) . ")";
        $stmt = $pdo->prepare($sql);
        foreach ($bind as $k => $v) {
            if ($k === ':status') {
                $stmt->bindValue($k, (string)$v, \PDO::PARAM_STR);
            } else {
                $stmt->bindValue($k, (int)$v, \PDO::PARAM_INT);
            }
        }
        $stmt->execute();
    }

    /**
     * @param array<int,array{order_id:int,courier_id:int,location:string}> $assignments
     */
    private function updateCourierCounts(PDO $pdo, array $assignments): void
    {
        if (empty($assignments)) {
            return;
        }

        $inc = []; // courier_id => count
        foreach ($assignments as $a) {
            $cid = (int)$a['courier_id'];
            $inc[$cid] = ($inc[$cid] ?? 0) + 1;
        }

        // Set-based update using CASE
        $cases = [];
        $ph = [];
        $bind = [];
        $i = 0;
        foreach ($inc as $cid => $count) {
            $cidK = ":cid{$i}";
            $cntK = ":cnt{$i}";
            $ph[] = $cidK;
            $cases[] = "WHEN id = {$cidK} THEN current_assigned_count + {$cntK}";
            $bind[$cidK] = $cid;
            $bind[$cntK] = $count;
            $i++;
        }

        $sql = "UPDATE couriers
                SET current_assigned_count = CASE " . implode(' ', $cases) . " ELSE current_assigned_count END
                WHERE id IN (" . implode(',', $ph) . ")";

        $stmt = $pdo->prepare($sql);
        foreach ($bind as $k => $v) {
            $stmt->bindValue($k, (int)$v, \PDO::PARAM_INT);
        }
        $stmt->execute();
    }

    private function completeRun(PDO $pdo, int $runId, string $status, int $assigned, int $unassigned, ?string $error): void
    {
        $stmt = $pdo->prepare(
            "UPDATE assignment_runs
             SET status=:s, assigned_count=:a, unassigned_count=:u, error_message=:e, completed_at=NOW()
             WHERE run_id=:id"
        );
        $stmt->execute([
            ':s' => $status,
            ':a' => $assigned,
            ':u' => $unassigned,
            ':e' => $error,
            ':id' => $runId,
        ]);
    }
}

