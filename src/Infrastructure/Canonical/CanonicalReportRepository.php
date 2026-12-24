<?php

declare(strict_types=1);

namespace InventoryApp\Infrastructure\Canonical;

use InvalidArgumentException;
use PDO;
use PDOException;
use Ramsey\Uuid\Uuid;

/**
 * Canonical PostgreSQL (inventory schema) repository for migration 0008: reports.
 *
 * What a report contains, the JSON shapes and the CSV bytes are all defined by functions in the
 * schema, so every backend returns the same thing. This class only opens the tenant's transaction
 * and calls them; nothing here should compute a figure. A null result means the id does not exist
 * for this tenant. JSON is decoded to objects, so an empty `filters` stays `{}`.
 */
class CanonicalReportRepository
{
    private const RESERVED_SCHEMAS = ['public', 'pg_catalog', 'information_schema'];
    private const INVALID_PARAMETER = '22023';

    public function __construct(private PDO $pdo, private string $schema = 'inventory')
    {
        if (!preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $schema) || in_array($schema, self::RESERVED_SCHEMAS, true)) {
            throw new InvalidArgumentException("Invalid canonical schema name: {$schema}");
        }
    }

    /** @return list<string|null> */
    private function call(string $tenantId, string $function, array $args = []): array
    {
        if (trim($tenantId) === '') {
            throw new InvalidArgumentException('tenantId is required for canonical RLS context');
        }
        $this->pdo->beginTransaction();
        try {
            $this->pdo->prepare("SELECT set_config('inventory.tenant_id', ?, true)")->execute([$tenantId]);
            $marks = implode(', ', array_fill(0, count($args), '?'));
            $stmt = $this->pdo->prepare("SELECT r::text FROM \"{$this->schema}\".{$function}({$marks}) AS r");
            $stmt->execute($args);
            $rows = $stmt->fetchAll(PDO::FETCH_COLUMN);
            $this->pdo->commit();
            return $rows;
        } catch (\Throwable $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            if ($e instanceof PDOException && (string)$e->getCode() === self::INVALID_PARAMETER) {
                throw new ReportValidationException(self::refusal($e), 0, $e);
            }
            throw $e;
        }
    }

    /** The function's own message, without the driver's prefix and context lines. */
    private static function refusal(PDOException $e): string
    {
        return preg_match('/ERROR:\s+(.+)/', $e->errorInfo[2] ?? $e->getMessage(), $m) === 1
            ? trim($m[1])
            : 'Invalid report request';
    }

    /** @return list<object> */
    private function many(string $tenantId, string $function, array $args = []): array
    {
        return array_map(
            static fn (string $json): object => json_decode($json, false, 512, JSON_THROW_ON_ERROR),
            array_values(array_filter($this->call($tenantId, $function, $args), static fn ($row): bool => $row !== null))
        );
    }

    private function one(string $tenantId, string $function, array $args): ?object
    {
        return $this->many($tenantId, $function, $args)[0] ?? null;
    }

    /** @param mixed $filters the decoded `filters`; an empty array is an empty object */
    public function create(string $tenantId, string $actorId, ?string $name, ?string $description, ?string $type, mixed $filters): object
    {
        $json = $filters === null || $filters === [] ? '{}' : json_encode($filters, JSON_THROW_ON_ERROR);
        return $this->one($tenantId, 'create_report', [Uuid::uuid4()->toString(), $name, $description, $type, $json, $actorId])
            ?? throw new \RuntimeException('create_report returned nothing');
    }

    public function list(string $tenantId): array
    {
        return $this->many($tenantId, 'list_reports');
    }

    public function run(string $tenantId, string $actorId, string $reportId, string $format): ?object
    {
        return $this->one($tenantId, 'run_report', [$reportId, Uuid::uuid4()->toString(), $format, $actorId]);
    }

    public function listExecutions(string $tenantId, int $limit = 100): array
    {
        return $this->many($tenantId, 'list_report_executions', [$limit]);
    }

    public function getExecution(string $tenantId, string $id): ?object
    {
        return $this->one($tenantId, 'get_report_execution', [$id]);
    }

    /** The finished file, or null when the execution failed or does not exist. */
    public function content(string $tenantId, string $id): ?string
    {
        return $this->call($tenantId, 'report_content', [$id])[0] ?? null;
    }

    public function schedule(string $tenantId, string $actorId, string $reportId, ?string $cron, string $format, string $delivery): ?object
    {
        return $this->one($tenantId, 'schedule_report', [$reportId, Uuid::uuid4()->toString(), $cron, $format, $delivery, $actorId]);
    }

    public function listSchedules(string $tenantId): array
    {
        return $this->many($tenantId, 'list_report_schedules');
    }

    public function setScheduleActive(string $tenantId, string $id, ?bool $active): ?object
    {
        return $this->one($tenantId, 'set_report_schedule_active', [$id, $active === null ? null : ($active ? 'true' : 'false')]);
    }

    /** Runs this tenant's due schedules, each at most once, and returns the executions. */
    public function runDue(string $tenantId, int $limit = 20): array
    {
        return $this->many($tenantId, 'run_due_reports', [$limit]);
    }
}
