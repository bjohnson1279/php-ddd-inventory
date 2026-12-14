<?php

declare(strict_types=1);

namespace InventoryApp\Infrastructure\Canonical;

use InvalidArgumentException;
use PDO;
use PDOException;
use Ramsey\Uuid\Uuid;
use RuntimeException;

/** The request or workflow does not exist for the authenticated tenant (HTTP 404). */
class ApprovalNotFoundException extends RuntimeException {}
/** The request is no longer open, the person already decided it, or a unique rule failed (HTTP 409). */
class ApprovalConflictException extends RuntimeException {}
/** The requester tried to decide their own request, or the decider lacks the step's role (HTTP 403). */
class ApprovalForbiddenException extends RuntimeException {}

/**
 * Explicit `inventory.*` repository for migration 0006 (approval_workflows, approval_requests,
 * approval_decisions).
 *
 * Every call runs in one transaction with `inventory.tenant_id` set locally, so forced RLS scopes
 * reads and rejects writes for any other tenant. The tenant, requester and decider always come from
 * the caller's authenticated identity. Approval state lives only in these tables, so a pending
 * request survives a restart and is visible to every backend sharing the schema. A request
 * snapshots its workflow's steps when it opens. Invalid input raises InvalidArgumentException (400).
 */
class CanonicalApprovalRepository
{
    private const RESERVED_SCHEMAS = ['public', 'pg_catalog', 'information_schema'];
    private const OPERATORS = ['>=', '>', '<=', '<', '==', '!='];
    private const OPEN_STATUSES = ['PENDING', 'ESCALATED'];
    private const DECISIONS = ['APPROVE' => 'APPROVED', 'APPROVED' => 'APPROVED', 'REJECT' => 'REJECTED', 'REJECTED' => 'REJECTED'];
    private const WORKFLOW_COLUMNS =
        'tenant_id, id, name, trigger_event, config, is_active, created_by, created_at, updated_at, version';
    private const REQUEST_COLUMNS =
        'tenant_id, id, workflow_id, trigger_event, reference_type, reference_id, requester_id, payload, '
        . 'steps, status, current_step, expires_at, created_at, updated_at, decided_at, version';

    private PDO $pdo;
    private string $schema;

    public function __construct(PDO $pdo, string $schema = 'inventory')
    {
        if (!preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $schema) || in_array($schema, self::RESERVED_SCHEMAS, true)) {
            throw new InvalidArgumentException("Invalid canonical schema name: {$schema}");
        }
        $this->pdo = $pdo;
        $this->schema = $schema;
    }

    public function getSchema(): string
    {
        return $this->schema;
    }

    private function tbl(string $name): string
    {
        return "\"{$this->schema}\".\"{$name}\"";
    }

    private function withTenantTx(string $tenantId, callable $fn)
    {
        if (trim($tenantId) === '') {
            throw new InvalidArgumentException('tenantId is required for canonical RLS context');
        }
        $this->pdo->beginTransaction();
        try {
            $stmt = $this->pdo->prepare("SELECT set_config('inventory.tenant_id', :tenant_id, true)");
            $stmt->execute([':tenant_id' => $tenantId]);
            $result = $fn($this->pdo);
            $this->pdo->commit();
            return $result;
        } catch (\Throwable $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }
    }

    private static function isUniqueViolation(\Throwable $e): bool
    {
        return $e instanceof PDOException && (string)$e->getCode() === '23505';
    }

    private static function isNumber($v): bool
    {
        return (is_int($v) || is_float($v)) && is_finite((float)$v);
    }

    /** Encodes an associative payload as a JSON object, keeping `{}` for an empty one. */
    private static function jsonObject(array $value): string
    {
        return $value === [] ? '{}' : json_encode($value, JSON_THROW_ON_ERROR);
    }

    private static function iso(?string $v): ?string
    {
        return $v === null ? null : (new \DateTimeImmutable($v))->format('Y-m-d\TH:i:s.vP');
    }

    /** Validates and normalizes a workflow config (array or JSON string) to {thresholds, steps}. */
    public static function normalizeConfig($config): array
    {
        if (is_string($config)) {
            $config = json_decode($config, true);
        }
        if (!is_array($config)) {
            throw new InvalidArgumentException('config must be an object with steps');
        }
        $stepsIn = $config['steps'] ?? null;
        if (!is_array($stepsIn) || $stepsIn === [] || !array_is_list($stepsIn)) {
            throw new InvalidArgumentException('Approval workflow must define at least one approval step.');
        }
        $steps = [];
        foreach ($stepsIn as $step) {
            $roles = is_array($step) ? ($step['approverRoles'] ?? null) : null;
            if (!is_array($roles) || $roles === []) {
                throw new InvalidArgumentException('each step needs a nonempty approverRoles list');
            }
            foreach ($roles as $role) {
                if (!is_string($role) || trim($role) === '') {
                    throw new InvalidArgumentException('each step needs a nonempty approverRoles list');
                }
            }
            $required = $step['requiredCount'] ?? 1;
            $timeout = $step['timeoutHours'] ?? 0;
            if (!is_int($required) || $required < 1) {
                throw new InvalidArgumentException('requiredCount must be a positive integer');
            }
            if (!self::isNumber($timeout) || $timeout < 0) {
                throw new InvalidArgumentException('timeoutHours must be a nonnegative number');
            }
            $steps[] = [
                'approverRoles' => array_values(array_map('trim', $roles)),
                'requiredCount' => $required,
                'timeoutHours' => $timeout,
            ];
        }
        $thresholdsIn = $config['thresholds'] ?? [];
        if (!is_array($thresholdsIn)) {
            throw new InvalidArgumentException('thresholds must be a list');
        }
        $thresholds = [];
        foreach ($thresholdsIn as $c) {
            if (
                !is_array($c) || !is_string($c['field'] ?? null) || trim($c['field']) === ''
                || !in_array($c['operator'] ?? null, self::OPERATORS, true) || !self::isNumber($c['value'] ?? null)
            ) {
                throw new InvalidArgumentException(
                    'each threshold needs a field, an operator (>=, >, <=, <, ==, !=) and a numeric value'
                );
            }
            $thresholds[] = ['field' => $c['field'], 'operator' => $c['operator'], 'value' => $c['value']];
        }
        return ['thresholds' => $thresholds, 'steps' => $steps];
    }

    /** All thresholds must hold (AND); no thresholds means every action needs approval. */
    public static function thresholdsMet(array $config, array $payload): bool
    {
        foreach ($config['thresholds'] ?? [] as $c) {
            $value = $payload[$c['field']] ?? null;
            if (!self::isNumber($value)) {
                return false;
            }
            $target = $c['value'];
            $ok = match ($c['operator']) {
                '>=' => $value >= $target,
                '>' => $value > $target,
                '<=' => $value <= $target,
                '<' => $value < $target,
                '==' => $value == $target,
                '!=' => $value != $target,
                default => false,
            };
            if (!$ok) {
                return false;
            }
        }
        return true;
    }

    /**
     * True when any of the decider's roles is one of the step's approverRoles. Roles compare trimmed
     * and case-insensitively, so a token role `warehouse_manager` matches a step role
     * `WAREHOUSE_MANAGER`. No role is implicitly an approver, admin included: a step names every role
     * that may decide it.
     *
     * @param array<string, mixed>|null $step
     * @param array<int, mixed> $deciderRoles
     */
    public static function deciderHoldsStepRole(?array $step, array $deciderRoles): bool
    {
        $norm = static fn ($r): string => is_string($r) ? strtoupper(trim($r)) : '';
        $allowed = array_filter(array_map($norm, is_array($step['approverRoles'] ?? null) ? $step['approverRoles'] : []));
        foreach ($deciderRoles as $role) {
            $r = $norm($role);
            if ($r !== '' && in_array($r, $allowed, true)) {
                return true;
            }
        }
        return false;
    }

    public static function normalizeDecision($decision): string
    {
        $key = is_string($decision) ? strtoupper(trim($decision)) : '';
        if (!isset(self::DECISIONS[$key])) {
            throw new InvalidArgumentException('decision must be APPROVED or REJECTED');
        }
        return self::DECISIONS[$key];
    }

    private function mapWorkflow(array $r): array
    {
        return [
            'id' => (string)$r['id'],
            'tenantId' => (string)$r['tenant_id'],
            'name' => (string)$r['name'],
            'triggerEvent' => (string)$r['trigger_event'],
            'config' => json_decode((string)$r['config'], true),
            'isActive' => (bool)$r['is_active'],
            'createdBy' => $r['created_by'] === null ? null : (string)$r['created_by'],
            'createdAt' => self::iso($r['created_at']),
            'updatedAt' => self::iso($r['updated_at']),
            'version' => (int)$r['version'],
        ];
    }

    private function mapRequest(array $r, array $decisions): array
    {
        $steps = json_decode((string)$r['steps'], true);
        $payload = json_decode((string)$r['payload'], true);
        return [
            'id' => (string)$r['id'],
            'tenantId' => (string)$r['tenant_id'],
            'workflowId' => (string)$r['workflow_id'],
            'triggerEvent' => (string)$r['trigger_event'],
            'referenceType' => (string)$r['reference_type'],
            'referenceId' => (string)$r['reference_id'],
            'requesterId' => (string)$r['requester_id'],
            'payload' => $payload === [] ? new \stdClass() : $payload,
            'steps' => $steps,
            'status' => (string)$r['status'],
            'currentStep' => (int)$r['current_step'],
            'totalSteps' => count($steps),
            'expiresAt' => self::iso($r['expires_at']),
            'createdAt' => self::iso($r['created_at']),
            'updatedAt' => self::iso($r['updated_at']),
            'decidedAt' => self::iso($r['decided_at']),
            'version' => (int)$r['version'],
            'decisions' => $decisions,
        ];
    }

    /** @return array<string, array<int, array>> decisions keyed by request id */
    private function decisionsFor(PDO $pdo, string $tenantId, array $requestIds): array
    {
        $out = array_fill_keys($requestIds, []);
        if ($requestIds === []) {
            return $out;
        }
        $placeholders = implode(', ', array_map(fn ($i) => ":r{$i}", array_keys($requestIds)));
        $stmt = $pdo->prepare(
            "SELECT id, request_id, step_index, decider_id, decision, notes, decided_at
               FROM {$this->tbl('approval_decisions')}
              WHERE tenant_id = :tenant_id AND request_id IN ({$placeholders})
              ORDER BY decided_at, step_index, id"
        );
        $params = [':tenant_id' => $tenantId];
        foreach (array_values($requestIds) as $i => $id) {
            $params[":r{$i}"] = $id;
        }
        $stmt->execute($params);
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $d) {
            $out[(string)$d['request_id']][] = [
                'id' => (string)$d['id'],
                'stepIndex' => (int)$d['step_index'],
                'deciderId' => (string)$d['decider_id'],
                'decision' => (string)$d['decision'],
                'notes' => $d['notes'] === null ? null : (string)$d['notes'],
                'decidedAt' => self::iso($d['decided_at']),
            ];
        }
        return $out;
    }

    private function loadRequest(PDO $pdo, string $tenantId, string $requestId, bool $lock = false): ?array
    {
        $stmt = $pdo->prepare(
            'SELECT ' . self::REQUEST_COLUMNS . " FROM {$this->tbl('approval_requests')}
              WHERE tenant_id = :tenant_id AND id = :id" . ($lock ? ' FOR UPDATE' : '')
        );
        $stmt->execute([':tenant_id' => $tenantId, ':id' => $requestId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            return null;
        }
        return $this->mapRequest($row, $this->decisionsFor($pdo, $tenantId, [$requestId])[$requestId]);
    }

    public function createWorkflow(
        string $tenantId,
        string $name,
        string $triggerEvent,
        $config,
        bool $isActive = true,
        ?string $createdBy = null
    ): array {
        $name = trim($name);
        $triggerEvent = trim($triggerEvent);
        if ($name === '' || $triggerEvent === '') {
            throw new InvalidArgumentException('name and triggerEvent are required');
        }
        $normalized = self::normalizeConfig($config);
        try {
            return $this->withTenantTx($tenantId, function (PDO $pdo) use ($tenantId, $name, $triggerEvent, $normalized, $isActive, $createdBy) {
                $stmt = $pdo->prepare(
                    "INSERT INTO {$this->tbl('approval_workflows')}
                     (tenant_id, id, name, trigger_event, config, is_active, created_by)
                     VALUES (:tenant_id, :id, :name, :trigger_event, CAST(:config AS jsonb), :is_active, :created_by)
                     RETURNING " . self::WORKFLOW_COLUMNS
                );
                $stmt->bindValue(':tenant_id', $tenantId);
                $stmt->bindValue(':id', Uuid::uuid4()->toString());
                $stmt->bindValue(':name', $name);
                $stmt->bindValue(':trigger_event', $triggerEvent);
                $stmt->bindValue(':config', json_encode($normalized, JSON_THROW_ON_ERROR));
                $stmt->bindValue(':is_active', $isActive, PDO::PARAM_BOOL);
                $stmt->bindValue(':created_by', $createdBy);
                $stmt->execute();
                return $this->mapWorkflow($stmt->fetch(PDO::FETCH_ASSOC));
            });
        } catch (PDOException $e) {
            if (self::isUniqueViolation($e)) {
                throw new ApprovalConflictException("An active approval workflow already exists for {$triggerEvent}", 0, $e);
            }
            throw $e;
        }
    }

    public function listWorkflows(string $tenantId): array
    {
        return $this->withTenantTx($tenantId, function (PDO $pdo) use ($tenantId) {
            $stmt = $pdo->prepare(
                'SELECT ' . self::WORKFLOW_COLUMNS . " FROM {$this->tbl('approval_workflows')}
                  WHERE tenant_id = :tenant_id ORDER BY created_at DESC, id ASC"
            );
            $stmt->execute([':tenant_id' => $tenantId]);
            return array_map(fn (array $r) => $this->mapWorkflow($r), $stmt->fetchAll(PDO::FETCH_ASSOC));
        });
    }

    /** Replaces name and/or config. Requests already open keep the steps they snapshotted. */
    public function updateWorkflow(string $tenantId, string $workflowId, ?string $name, $config): array
    {
        $normalized = $config === null ? null : self::normalizeConfig($config);
        $name = $name === null ? null : trim($name);
        if ($name === '') {
            throw new InvalidArgumentException('name cannot be empty');
        }
        return $this->withTenantTx($tenantId, function (PDO $pdo) use ($tenantId, $workflowId, $name, $normalized) {
            $stmt = $pdo->prepare(
                "UPDATE {$this->tbl('approval_workflows')}
                    SET name = COALESCE(:name, name),
                        config = COALESCE(CAST(:config AS jsonb), config),
                        updated_at = now(), version = version + 1
                  WHERE tenant_id = :tenant_id AND id = :id
                  RETURNING " . self::WORKFLOW_COLUMNS
            );
            $stmt->execute([
                ':name' => $name,
                ':config' => $normalized === null ? null : json_encode($normalized, JSON_THROW_ON_ERROR),
                ':tenant_id' => $tenantId,
                ':id' => $workflowId,
            ]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!$row) {
                throw new ApprovalNotFoundException('Workflow not found');
            }
            return $this->mapWorkflow($row);
        });
    }

    /** Flips is_active; activating fails with 409 when another workflow is active for the trigger. */
    public function toggleWorkflow(string $tenantId, string $workflowId): array
    {
        try {
            return $this->withTenantTx($tenantId, function (PDO $pdo) use ($tenantId, $workflowId) {
                $stmt = $pdo->prepare(
                    "UPDATE {$this->tbl('approval_workflows')}
                        SET is_active = NOT is_active, updated_at = now(), version = version + 1
                      WHERE tenant_id = :tenant_id AND id = :id
                      RETURNING " . self::WORKFLOW_COLUMNS
                );
                $stmt->execute([':tenant_id' => $tenantId, ':id' => $workflowId]);
                $row = $stmt->fetch(PDO::FETCH_ASSOC);
                if (!$row) {
                    throw new ApprovalNotFoundException('Workflow not found');
                }
                return $this->mapWorkflow($row);
            });
        } catch (PDOException $e) {
            if (self::isUniqueViolation($e)) {
                throw new ApprovalConflictException('Another approval workflow is already active for this trigger', 0, $e);
            }
            throw $e;
        }
    }

    /** Opens a request when the trigger's active workflow applies; returns null when it does not. */
    public function openRequest(
        string $tenantId,
        string $requesterId,
        string $triggerEvent,
        string $referenceType,
        string $referenceId,
        array $payload = []
    ): ?array {
        if (trim($requesterId) === '') {
            throw new InvalidArgumentException('an authenticated requester is required');
        }
        $triggerEvent = trim($triggerEvent);
        $referenceType = trim($referenceType);
        $referenceId = trim($referenceId);
        if ($triggerEvent === '' || $referenceType === '' || $referenceId === '') {
            throw new InvalidArgumentException('triggerEvent, referenceType and referenceId are required');
        }
        if ($payload !== [] && array_is_list($payload)) {
            throw new InvalidArgumentException('payload must be an object');
        }
        try {
            return $this->withTenantTx($tenantId, function (PDO $pdo) use (
                $tenantId, $requesterId, $triggerEvent, $referenceType, $referenceId, $payload
            ) {
                $stmt = $pdo->prepare(
                    'SELECT ' . self::WORKFLOW_COLUMNS . " FROM {$this->tbl('approval_workflows')}
                      WHERE tenant_id = :tenant_id AND trigger_event = :trigger_event AND is_active"
                );
                $stmt->execute([':tenant_id' => $tenantId, ':trigger_event' => $triggerEvent]);
                $row = $stmt->fetch(PDO::FETCH_ASSOC);
                if (!$row) {
                    return null;
                }
                $workflow = $this->mapWorkflow($row);
                if (!self::thresholdsMet($workflow['config'], $payload)) {
                    return null;
                }
                $steps = $workflow['config']['steps'];
                $insert = $pdo->prepare(
                    "INSERT INTO {$this->tbl('approval_requests')}
                     (tenant_id, id, workflow_id, trigger_event, reference_type, reference_id, requester_id,
                      payload, steps, status, current_step, expires_at)
                     VALUES (:tenant_id, :id, :workflow_id, :trigger_event, :reference_type, :reference_id, :requester_id,
                             CAST(:payload AS jsonb), CAST(:steps AS jsonb), 'PENDING', 0,
                             CASE WHEN CAST(:timeout AS double precision) > 0
                                  THEN now() + make_interval(secs => CAST(:timeout2 AS double precision) * 3600) END)
                     RETURNING " . self::REQUEST_COLUMNS
                );
                $timeout = (string)(float)($steps[0]['timeoutHours'] ?? 0);
                $insert->execute([
                    ':tenant_id' => $tenantId,
                    ':id' => Uuid::uuid4()->toString(),
                    ':workflow_id' => $workflow['id'],
                    ':trigger_event' => $triggerEvent,
                    ':reference_type' => $referenceType,
                    ':reference_id' => $referenceId,
                    ':requester_id' => $requesterId,
                    ':payload' => self::jsonObject($payload),
                    ':steps' => json_encode($steps, JSON_THROW_ON_ERROR),
                    ':timeout' => $timeout,
                    ':timeout2' => $timeout,
                ]);
                return $this->mapRequest($insert->fetch(PDO::FETCH_ASSOC), []);
            });
        } catch (PDOException $e) {
            if (self::isUniqueViolation($e)) {
                throw new ApprovalConflictException("An approval request is already open for {$referenceType} {$referenceId}", 0, $e);
            }
            throw $e;
        }
    }

    public function listPending(string $tenantId): array
    {
        return $this->withTenantTx($tenantId, function (PDO $pdo) use ($tenantId) {
            $stmt = $pdo->prepare(
                'SELECT ' . self::REQUEST_COLUMNS . " FROM {$this->tbl('approval_requests')}
                  WHERE tenant_id = :tenant_id AND status IN ('PENDING', 'ESCALATED')
                  ORDER BY created_at DESC, id ASC"
            );
            $stmt->execute([':tenant_id' => $tenantId]);
            $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
            $decisions = $this->decisionsFor($pdo, $tenantId, array_map(fn ($r) => (string)$r['id'], $rows));
            return array_map(fn (array $r) => $this->mapRequest($r, $decisions[(string)$r['id']]), $rows);
        });
    }

    public function getRequest(string $tenantId, string $requestId): ?array
    {
        return $this->withTenantTx($tenantId, fn (PDO $pdo) => $this->loadRequest($pdo, $tenantId, $requestId));
    }

    /**
     * Records one person's decision on the current step and advances the request. A rejection
     * closes the request; an approval closes the step once it has requiredCount approvals, and the
     * request once its last step closes.
     */
    /**
     * Records one person's decision on the current step and advances the request.
     *
     * `$deciderRoles` are the roles of the verified token's user. The decider must hold one of the
     * current step's approverRoles (403 otherwise). The check runs on the row locked FOR UPDATE, so it
     * is made against the step the decision is recorded on.
     *
     * @param array<int, string> $deciderRoles
     */
    public function decide(string $tenantId, string $requestId, string $deciderId, array $deciderRoles, $decision, ?string $notes = null): array
    {
        $verdict = self::normalizeDecision($decision);
        if (trim($deciderId) === '') {
            throw new InvalidArgumentException('an authenticated decider is required');
        }
        try {
            return $this->withTenantTx($tenantId, function (PDO $pdo) use ($tenantId, $requestId, $deciderId, $deciderRoles, $verdict, $notes) {
                $req = $this->loadRequest($pdo, $tenantId, $requestId, true);
                if ($req === null) {
                    throw new ApprovalNotFoundException('Approval request not found');
                }
                if (!in_array($req['status'], self::OPEN_STATUSES, true)) {
                    throw new ApprovalConflictException("Approval request is {$req['status']}, not open");
                }
                if ($req['requesterId'] === $deciderId) {
                    throw new ApprovalForbiddenException('The requester cannot decide their own approval request');
                }
                foreach ($req['decisions'] as $d) {
                    if ($d['deciderId'] === $deciderId) {
                        throw new ApprovalConflictException('You have already decided this approval request');
                    }
                }

                $stepIndex = $req['currentStep'];
                $step = $req['steps'][$stepIndex] ?? null;
                if (!self::deciderHoldsStepRole(is_array($step) ? $step : null, $deciderRoles)) {
                    $needed = implode(', ', is_array($step['approverRoles'] ?? null) ? $step['approverRoles'] : []);
                    throw new ApprovalForbiddenException(
                        'Step ' . ($stepIndex + 1) . " of this approval request can only be decided by: {$needed}"
                    );
                }
                $pdo->prepare(
                    "INSERT INTO {$this->tbl('approval_decisions')}
                     (tenant_id, id, request_id, step_index, decider_id, decision, notes)
                     VALUES (:tenant_id, :id, :request_id, :step_index, :decider_id, :decision, :notes)"
                )->execute([
                    ':tenant_id' => $tenantId,
                    ':id' => Uuid::uuid4()->toString(),
                    ':request_id' => $requestId,
                    ':step_index' => $stepIndex,
                    ':decider_id' => $deciderId,
                    ':decision' => $verdict,
                    ':notes' => $notes,
                ]);

                $status = $req['status'];
                $nextStep = $stepIndex;
                $timeout = 0.0;
                if ($verdict === 'REJECTED') {
                    $status = 'REJECTED';
                } else {
                    $approvals = 1;
                    foreach ($req['decisions'] as $d) {
                        if ($d['stepIndex'] === $stepIndex && $d['decision'] === 'APPROVED') {
                            $approvals++;
                        }
                    }
                    if ($approvals >= (int)($req['steps'][$stepIndex]['requiredCount'] ?? 1)) {
                        if ($stepIndex + 1 >= $req['totalSteps']) {
                            $status = 'APPROVED';
                        } else {
                            $status = 'PENDING';
                            $nextStep = $stepIndex + 1;
                            $timeout = (float)($req['steps'][$nextStep]['timeoutHours'] ?? 0);
                        }
                    }
                }
                $closed = in_array($status, ['APPROVED', 'REJECTED'], true);
                $advanced = $nextStep !== $stepIndex;
                $expiry = $closed ? 'NULL'
                    : ($advanced
                        ? ($timeout > 0 ? 'now() + make_interval(secs => CAST(:timeout AS double precision) * 3600)' : 'NULL')
                        : 'expires_at');
                $update = $pdo->prepare(
                    "UPDATE {$this->tbl('approval_requests')}
                        SET status = :status, current_step = :step,
                            decided_at = " . ($closed ? 'now()' : 'decided_at') . ",
                            expires_at = {$expiry},
                            updated_at = now(), version = version + 1
                      WHERE tenant_id = :tenant_id AND id = :id"
                );
                $params = [':status' => $status, ':step' => $nextStep, ':tenant_id' => $tenantId, ':id' => $requestId];
                if (str_contains($expiry, ':timeout')) {
                    $params[':timeout'] = (string)$timeout;
                }
                $update->execute($params);
                $updated = $this->loadRequest($pdo, $tenantId, $requestId);
                if ($updated === null) {
                    throw new ApprovalNotFoundException('Approval request not found');
                }
                return $updated;
            });
        } catch (PDOException $e) {
            if (self::isUniqueViolation($e)) {
                throw new ApprovalConflictException('You have already decided this approval request', 0, $e);
            }
            throw $e;
        }
    }
}
