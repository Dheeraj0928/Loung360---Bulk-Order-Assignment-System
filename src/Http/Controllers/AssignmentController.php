<?php

declare(strict_types=1);

namespace Loung360\Http\Controllers;

use Loung360\Db\Db;
use Loung360\Http\Request;
use Loung360\Http\Response;
use Loung360\Services\AssignmentService;

final class AssignmentController
{
    /**
     * POST /assignments/bulk
     * JSON: { "limit": 500, "location": "CITYZONE_A", "requested_by": "ops@company.com" }
     * @param array<string,string> $params
     */
    public function bulkAssign(array $params = []): void
    {
        $body = Request::jsonBody();

        $limit = isset($body['limit']) ? (int)$body['limit'] : 500;
        $location = isset($body['location']) ? trim((string)$body['location']) : null;
        $requestedBy = isset($body['requested_by']) ? trim((string)$body['requested_by']) : null;

        if ($location === '') {
            $location = null;
        }
        if ($requestedBy === '') {
            $requestedBy = null;
        }

        if ($limit < 1 || $limit > 5000) {
            Response::error('INVALID_LIMIT', 'limit must be between 1 and 5000', 422);
            return;
        }

        $svc = new AssignmentService();

        try {
            $result = $svc->bulkAssign($limit, $location, $requestedBy);
            Response::json($result, 201);
        } catch (\PDOException $e) {
            // Map common transient DB errors for retry by caller
            $msg = $e->getMessage();
            $retryable = str_contains($msg, 'Deadlock') || str_contains($msg, 'Lock wait timeout');

            Response::error(
                $retryable ? 'RETRYABLE_DB_ERROR' : 'DB_ERROR',
                $retryable ? 'Temporary DB contention; retry this request' : 'Database error',
                500,
                ['details' => $msg]
            );
        } catch (\Throwable $e) {
            Response::error('INTERNAL_ERROR', 'Unexpected error', 500, ['details' => $e->getMessage()]);
        }
    }

    /**
     * GET /assignments/{run_id}
     * @param array<string,string> $params
     */
    public function viewRun(array $params): void
    {
        $runId = isset($params['run_id']) ? (int)$params['run_id'] : 0;
        if ($runId <= 0) {
            Response::error('INVALID_RUN_ID', 'run_id must be a positive integer', 422);
            return;
        }

        $pdo = Db::pdo();

        $stmt = $pdo->prepare("SELECT * FROM assignment_runs WHERE run_id = :id");
        $stmt->execute([':id' => $runId]);
        $run = $stmt->fetch();

        if (!$run) {
            Response::error('NOT_FOUND', 'Run not found', 404);
            return;
        }

        $stmtA = $pdo->prepare(
            "SELECT oa.assignment_id, oa.order_id, oa.courier_id, oa.assignment_date, o.delivery_location
             FROM order_assignments oa
             INNER JOIN orders o ON o.order_id = oa.order_id
             WHERE oa.run_id = :id
             ORDER BY oa.assignment_id ASC"
        );
        $stmtA->execute([':id' => $runId]);
        $assignments = $stmtA->fetchAll();

        $stmtF = $pdo->prepare(
            "SELECT failure_id, order_id, reason_code, message, created_at
             FROM assignment_failures
             WHERE run_id = :id
             ORDER BY failure_id ASC"
        );
        $stmtF->execute([':id' => $runId]);
        $failures = $stmtF->fetchAll();

        Response::json([
            'run' => $run,
            'assignments' => $assignments,
            'failures' => $failures,
        ]);
    }
}

