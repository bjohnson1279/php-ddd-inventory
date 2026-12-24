<?php

declare(strict_types=1);

namespace InventoryApp\Infrastructure\Http\Controllers;

use InventoryApp\Infrastructure\Canonical\CanonicalReportRepository;
use InventoryApp\Infrastructure\Canonical\ReportValidationException;
use InventoryApp\Infrastructure\Http\FileResponse;
use InventoryApp\Infrastructure\Http\Response;

/**
 * Report routes for STORAGE_MODE=canonical, on the shared inventory.report_* tables (migration
 * 0008) under forced RLS.
 *
 * The router passes the tenant and user from the verified token. A tenantId in the body is never
 * used to choose where anything is read or written; one that names another tenant is a 403.
 */
class CanonicalReportController
{
    public function __construct(private CanonicalReportRepository $repo)
    {
    }

    private function run(string $tenantId, ?string $userId, array $input, callable $fn): Response
    {
        if (trim($tenantId) === '') {
            return new Response(['error' => 'Invalid or missing authenticated tenant context'], 401);
        }
        $claimed = $input['tenantId'] ?? $input['tenant_id'] ?? null;
        if ($claimed !== null && $claimed !== '' && $claimed !== $tenantId) {
            return new Response(['error' => 'Tenant ID mismatch'], 403);
        }
        if ($userId === null || trim($userId) === '') {
            return new Response(['error' => 'Token has no subject'], 401);
        }
        try {
            return $fn();
        } catch (ReportValidationException $e) {
            return new Response(['error' => $e->getMessage()], 400);
        } catch (\Throwable $e) {
            error_log('[CanonicalReportController] ' . $e->getMessage());
            return new Response(['error' => 'Internal server error'], 500);
        }
    }

    private function read(string $tenantId, callable $fn, array $input = []): Response
    {
        return $this->run($tenantId, '-', $input, $fn);
    }

    private static function notFound(string $what = 'Report'): Response
    {
        return new Response(['error' => "{$what} not found"], 404);
    }

    private static function str(array $input, string $key, ?string $default = null): ?string
    {
        return is_scalar($input[$key] ?? null) ? (string)$input[$key] : $default;
    }

    public function create(string $tenantId, ?string $userId, array $input): Response
    {
        return $this->run($tenantId, $userId, $input, fn () => new Response(['success' => true, 'report' => $this->repo->create(
            $tenantId,
            (string)$userId,
            self::str($input, 'name'),
            self::str($input, 'description'),
            self::str($input, 'type'),
            $input['filters'] ?? null
        )], 201));
    }

    public function list(string $tenantId): Response
    {
        return $this->read($tenantId, fn () => new Response(['reports' => $this->repo->list($tenantId)]));
    }

    /** Runs the report now. The execution comes back finished: COMPLETED, or FAILED with its reason. */
    public function execute(string $tenantId, ?string $userId, string $reportId, array $input): Response
    {
        return $this->run($tenantId, $userId, $input, function () use ($tenantId, $userId, $reportId, $input) {
            $execution = $this->repo->run($tenantId, (string)$userId, $reportId, (string)self::str($input, 'format', 'csv'));
            return $execution === null
                ? self::notFound()
                : new Response(['success' => true, 'executionId' => $execution->id, 'execution' => $execution], 202);
        });
    }

    public function executions(string $tenantId): Response
    {
        return $this->read($tenantId, fn () => new Response(['executions' => $this->repo->listExecutions($tenantId)]));
    }

    public function execution(string $tenantId, string $id): Response
    {
        return $this->read($tenantId, function () use ($tenantId, $id) {
            $execution = $this->repo->getExecution($tenantId, $id);
            return $execution === null ? self::notFound() : new Response(['execution' => $execution]);
        });
    }

    public function content(string $tenantId, string $id): Response
    {
        return $this->read($tenantId, function () use ($tenantId, $id) {
            $execution = $this->repo->getExecution($tenantId, $id);
            if ($execution === null) {
                return self::notFound();
            }
            $content = $this->repo->content($tenantId, $id);
            if ($content === null) {
                return new Response(['error' => $execution->error ?? 'Report export is not completed'], 409);
            }
            $type = $execution->format === 'csv' ? 'text/csv; charset=utf-8' : 'application/json; charset=utf-8';
            return new FileResponse($content, $type, "report-{$execution->id}.{$execution->format}");
        });
    }

    public function schedule(string $tenantId, ?string $userId, string $reportId, array $input): Response
    {
        return $this->run($tenantId, $userId, $input, function () use ($tenantId, $userId, $reportId, $input) {
            $schedule = $this->repo->schedule(
                $tenantId,
                (string)$userId,
                $reportId,
                self::str($input, 'cronExpression'),
                (string)self::str($input, 'format', 'csv'),
                (string)self::str($input, 'deliveryMethod', 'INTERNAL')
            );
            return $schedule === null ? self::notFound() : new Response(['success' => true, 'schedule' => $schedule], 201);
        });
    }

    public function schedules(string $tenantId): Response
    {
        return $this->read($tenantId, fn () => new Response(['schedules' => $this->repo->listSchedules($tenantId)]));
    }

    public function setScheduleActive(string $tenantId, string $id, array $input): Response
    {
        return $this->read($tenantId, function () use ($tenantId, $id, $input) {
            $active = is_bool($input['active'] ?? null) ? $input['active'] : null;
            $schedule = $this->repo->setScheduleActive($tenantId, $id, $active);
            return $schedule === null ? self::notFound('Schedule') : new Response(['schedule' => $schedule]);
        }, $input);
    }

    public function runDue(string $tenantId): Response
    {
        return $this->read($tenantId, fn () => new Response(['executions' => $this->repo->runDue($tenantId)]));
    }
}
