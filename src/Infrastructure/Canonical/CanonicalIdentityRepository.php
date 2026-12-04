<?php

declare(strict_types=1);

namespace InventoryApp\Infrastructure\Canonical;

use InvalidArgumentException;
use PDO;

/**
 * Explicit `inventory.*` repository for Identity & RBAC (migrations 0001 + 0003).
 *
 * - Sets transaction-local RLS context via `set_config('inventory.tenant_id', :tenant_id, true)`
 * - Normalizes emails (`lower(btrim(email))`)
 * - Maintains `users.role` strictly as a compatibility projection (`NONE`, single `role_id`,
 *   or `MULTIPLE`) and NEVER trusts `users.role` for authorization checks.
 */
class CanonicalIdentityRepository
{
    private const RESERVED_SCHEMAS = ['public', 'pg_catalog', 'information_schema'];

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

    private function normalizeEmail(string $email): string
    {
        $normalized = strtolower(trim($email));
        if ($normalized === '') {
            throw new InvalidArgumentException('email must be a non-empty string');
        }
        return $normalized;
    }

    private function encodeMetadata(?array $metadata): string
    {
        if ($metadata === null || $metadata === []) {
            return '{}';
        }
        if (array_is_list($metadata)) {
            throw new InvalidArgumentException('sourceMetadata must be an associative array (JSON object)');
        }
        $encoded = json_encode($metadata);
        if ($encoded === false) {
            throw new InvalidArgumentException('Failed to encode sourceMetadata as JSON');
        }
        return $encoded;
    }

    private function decodeMetadata($raw): array
    {
        if ($raw === null) {
            return [];
        }
        if (is_array($raw)) {
            return $raw;
        }
        if (is_string($raw)) {
            $decoded = json_decode($raw, true);
            return is_array($decoded) ? $decoded : [];
        }
        return [];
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

    private function mapTenant(array $row): array
    {
        return [
            'id' => (string)$row['id'],
            'name' => (string)$row['name'],
            'sourceMetadata' => $this->decodeMetadata($row['source_metadata'] ?? null),
            'createdAt' => isset($row['created_at']) ? (string)$row['created_at'] : null,
        ];
    }

    private function mapUser(array $row): array
    {
        $activeRaw = $row['active'] ?? false;
        $active = is_bool($activeRaw)
            ? $activeRaw
            : in_array(strtolower((string)$activeRaw), ['1', 't', 'true'], true);

        return [
            'tenantId' => (string)$row['tenant_id'],
            'id' => (string)$row['id'],
            'email' => (string)$row['email'],
            'passwordHash' => (string)$row['password_hash'],
            'role' => (string)$row['role'],
            'active' => $active,
            'displayName' => isset($row['display_name']) ? (string)$row['display_name'] : null,
            'sourceMetadata' => $this->decodeMetadata($row['source_metadata'] ?? null),
            'createdAt' => isset($row['created_at']) ? (string)$row['created_at'] : null,
        ];
    }

    private function syncUserRoleProjection(PDO $pdo, string $tenantId, string $userId): string
    {
        $stmt = $pdo->prepare(
            "SELECT role_id FROM {$this->tbl('user_roles')} " .
            "WHERE tenant_id = :tenant_id AND user_id = :user_id " .
            "ORDER BY role_id ASC"
        );
        $stmt->execute([':tenant_id' => $tenantId, ':user_id' => $userId]);
        $roleIds = array_map(
            static fn ($r) => (string)$r['role_id'],
            $stmt->fetchAll(PDO::FETCH_ASSOC)
        );
        $count = count($roleIds);
        $projected = $count === 1 ? $roleIds[0] : ($count > 1 ? 'MULTIPLE' : 'NONE');

        $upd = $pdo->prepare(
            "UPDATE {$this->tbl('users')} SET role = :role " .
            "WHERE tenant_id = :tenant_id AND id = :user_id"
        );
        $upd->execute([
            ':role' => $projected,
            ':tenant_id' => $tenantId,
            ':user_id' => $userId,
        ]);
        return $projected;
    }

    // ------------------------------------------------------------------
    // Tenants
    // ------------------------------------------------------------------

    public function upsertTenant(string $tenantId, string $name, ?array $sourceMetadata = null): array
    {
        if (trim($name) === '') {
            throw new InvalidArgumentException('tenant name must be non-empty');
        }
        $metaJson = $this->encodeMetadata($sourceMetadata);
        return $this->withTenantTx($tenantId, function (PDO $pdo) use ($tenantId, $name, $metaJson) {
            $stmt = $pdo->prepare(
                "INSERT INTO {$this->tbl('tenants')} (id, name, source_metadata) " .
                "VALUES (:id, :name, CAST(:source_metadata AS jsonb)) " .
                "ON CONFLICT (id) DO UPDATE " .
                "SET name = EXCLUDED.name, source_metadata = EXCLUDED.source_metadata " .
                "RETURNING id, name, source_metadata, created_at"
            );
            $stmt->execute([
                ':id' => $tenantId,
                ':name' => $name,
                ':source_metadata' => $metaJson,
            ]);
            return $this->mapTenant($stmt->fetch(PDO::FETCH_ASSOC));
        });
    }

    public function getTenant(string $tenantId): ?array
    {
        return $this->withTenantTx($tenantId, function (PDO $pdo) use ($tenantId) {
            $stmt = $pdo->prepare(
                "SELECT id, name, source_metadata, created_at " .
                "FROM {$this->tbl('tenants')} WHERE id = :id"
            );
            $stmt->execute([':id' => $tenantId]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            return $row !== false ? $this->mapTenant($row) : null;
        });
    }

    // ------------------------------------------------------------------
    // Permissions & Roles
    // ------------------------------------------------------------------

    public function upsertPermission(string $tenantId, string $permissionId, ?array $sourceMetadata = null): array
    {
        if (trim($permissionId) === '') {
            throw new InvalidArgumentException('permissionId must be non-empty');
        }
        $metaJson = $this->encodeMetadata($sourceMetadata);
        return $this->withTenantTx($tenantId, function (PDO $pdo) use ($tenantId, $permissionId, $metaJson) {
            $stmt = $pdo->prepare(
                "INSERT INTO {$this->tbl('permissions')} (tenant_id, id, source_metadata) " .
                "VALUES (:tenant_id, :id, CAST(:source_metadata AS jsonb)) " .
                "ON CONFLICT (tenant_id, id) DO UPDATE " .
                "SET source_metadata = EXCLUDED.source_metadata " .
                "RETURNING tenant_id, id, source_metadata"
            );
            $stmt->execute([
                ':tenant_id' => $tenantId,
                ':id' => $permissionId,
                ':source_metadata' => $metaJson,
            ]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            return [
                'tenantId' => (string)$row['tenant_id'],
                'id' => (string)$row['id'],
                'sourceMetadata' => $this->decodeMetadata($row['source_metadata'] ?? null),
            ];
        });
    }

    public function upsertRole(string $tenantId, string $roleId, string $name, ?array $sourceMetadata = null): array
    {
        if (trim($roleId) === '') {
            throw new InvalidArgumentException('roleId must be non-empty');
        }
        if (trim($name) === '') {
            throw new InvalidArgumentException('role name must be non-empty');
        }
        $metaJson = $this->encodeMetadata($sourceMetadata);
        return $this->withTenantTx($tenantId, function (PDO $pdo) use ($tenantId, $roleId, $name, $metaJson) {
            $stmt = $pdo->prepare(
                "INSERT INTO {$this->tbl('roles')} (tenant_id, id, name, source_metadata) " .
                "VALUES (:tenant_id, :id, :name, CAST(:source_metadata AS jsonb)) " .
                "ON CONFLICT (tenant_id, id) DO UPDATE " .
                "SET name = EXCLUDED.name, source_metadata = EXCLUDED.source_metadata " .
                "RETURNING tenant_id, id, name, source_metadata"
            );
            $stmt->execute([
                ':tenant_id' => $tenantId,
                ':id' => $roleId,
                ':name' => $name,
                ':source_metadata' => $metaJson,
            ]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            return [
                'tenantId' => (string)$row['tenant_id'],
                'id' => (string)$row['id'],
                'name' => (string)$row['name'],
                'sourceMetadata' => $this->decodeMetadata($row['source_metadata'] ?? null),
            ];
        });
    }

    public function grantPermissionToRole(
        string $tenantId,
        string $roleId,
        string $permissionId,
        ?array $sourceMetadata = null
    ): void {
        $metaJson = $this->encodeMetadata($sourceMetadata);
        $this->withTenantTx($tenantId, function (PDO $pdo) use ($tenantId, $roleId, $permissionId, $metaJson) {
            $stmt = $pdo->prepare(
                "INSERT INTO {$this->tbl('role_permissions')} " .
                "(tenant_id, role_id, permission_id, source_metadata) " .
                "VALUES (:tenant_id, :role_id, :permission_id, CAST(:source_metadata AS jsonb)) " .
                "ON CONFLICT (tenant_id, role_id, permission_id) DO NOTHING"
            );
            $stmt->execute([
                ':tenant_id' => $tenantId,
                ':role_id' => $roleId,
                ':permission_id' => $permissionId,
                ':source_metadata' => $metaJson,
            ]);
        });
    }

    public function revokePermissionFromRole(string $tenantId, string $roleId, string $permissionId): bool
    {
        return $this->withTenantTx($tenantId, function (PDO $pdo) use ($tenantId, $roleId, $permissionId) {
            $stmt = $pdo->prepare(
                "DELETE FROM {$this->tbl('role_permissions')} " .
                "WHERE tenant_id = :tenant_id AND role_id = :role_id AND permission_id = :permission_id"
            );
            $stmt->execute([
                ':tenant_id' => $tenantId,
                ':role_id' => $roleId,
                ':permission_id' => $permissionId,
            ]);
            return $stmt->rowCount() > 0;
        });
    }

    public function listRolePermissions(string $tenantId, string $roleId): array
    {
        return $this->withTenantTx($tenantId, function (PDO $pdo) use ($tenantId, $roleId) {
            $stmt = $pdo->prepare(
                "SELECT permission_id FROM {$this->tbl('role_permissions')} " .
                "WHERE tenant_id = :tenant_id AND role_id = :role_id " .
                "ORDER BY permission_id ASC"
            );
            $stmt->execute([':tenant_id' => $tenantId, ':role_id' => $roleId]);
            return array_map(
                static fn ($r) => (string)$r['permission_id'],
                $stmt->fetchAll(PDO::FETCH_ASSOC)
            );
        });
    }

    // ------------------------------------------------------------------
    // Users & Role Memberships
    // ------------------------------------------------------------------

    public function createUser(
        string $tenantId,
        string $userId,
        string $email,
        string $passwordHash,
        string $role = 'NONE',
        bool $active = true,
        ?string $displayName = null,
        ?array $sourceMetadata = null
    ): array {
        $normEmail = $this->normalizeEmail($email);
        $metaJson = $this->encodeMetadata($sourceMetadata);
        return $this->withTenantTx(
            $tenantId,
            function (PDO $pdo) use ($tenantId, $userId, $normEmail, $passwordHash, $role, $active, $displayName, $metaJson) {
                $stmt = $pdo->prepare(
                    "INSERT INTO {$this->tbl('users')} " .
                    "(tenant_id, id, email, password_hash, role, active, display_name, source_metadata) " .
                    "VALUES (:tenant_id, :id, :email, :password_hash, :role, CAST(:active AS boolean), " .
                    ":display_name, CAST(:source_metadata AS jsonb)) " .
                    "RETURNING tenant_id, id, email, password_hash, role, active, " .
                    "display_name, source_metadata, created_at"
                );
                $stmt->execute([
                    ':tenant_id' => $tenantId,
                    ':id' => $userId,
                    ':email' => $normEmail,
                    ':password_hash' => $passwordHash,
                    ':role' => $role,
                    ':active' => $active ? 'true' : 'false',
                    ':display_name' => $displayName,
                    ':source_metadata' => $metaJson,
                ]);
                return $this->mapUser($stmt->fetch(PDO::FETCH_ASSOC));
            }
        );
    }

    public function getUserById(string $tenantId, string $userId): ?array
    {
        return $this->withTenantTx($tenantId, function (PDO $pdo) use ($tenantId, $userId) {
            $stmt = $pdo->prepare(
                "SELECT tenant_id, id, email, password_hash, role, active, " .
                "display_name, source_metadata, created_at " .
                "FROM {$this->tbl('users')} " .
                "WHERE tenant_id = :tenant_id AND id = :id"
            );
            $stmt->execute([':tenant_id' => $tenantId, ':id' => $userId]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            return $row !== false ? $this->mapUser($row) : null;
        });
    }

    public function getUserByEmail(string $tenantId, string $email): ?array
    {
        $normEmail = $this->normalizeEmail($email);
        return $this->withTenantTx($tenantId, function (PDO $pdo) use ($tenantId, $normEmail) {
            $stmt = $pdo->prepare(
                "SELECT tenant_id, id, email, password_hash, role, active, " .
                "display_name, source_metadata, created_at " .
                "FROM {$this->tbl('users')} " .
                "WHERE tenant_id = :tenant_id AND email = :email"
            );
            $stmt->execute([':tenant_id' => $tenantId, ':email' => $normEmail]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            return $row !== false ? $this->mapUser($row) : null;
        });
    }

    public function setUserActive(string $tenantId, string $userId, bool $active): ?array
    {
        return $this->withTenantTx($tenantId, function (PDO $pdo) use ($tenantId, $userId, $active) {
            $stmt = $pdo->prepare(
                "UPDATE {$this->tbl('users')} SET active = CAST(:active AS boolean) " .
                "WHERE tenant_id = :tenant_id AND id = :id " .
                "RETURNING tenant_id, id, email, password_hash, role, active, " .
                "display_name, source_metadata, created_at"
            );
            $stmt->execute([
                ':active' => $active ? 'true' : 'false',
                ':tenant_id' => $tenantId,
                ':id' => $userId,
            ]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            return $row !== false ? $this->mapUser($row) : null;
        });
    }

    public function assignRoleToUser(
        string $tenantId,
        string $userId,
        string $roleId,
        ?array $sourceMetadata = null
    ): string {
        $metaJson = $this->encodeMetadata($sourceMetadata);
        return $this->withTenantTx($tenantId, function (PDO $pdo) use ($tenantId, $userId, $roleId, $metaJson) {
            $stmt = $pdo->prepare(
                "INSERT INTO {$this->tbl('user_roles')} " .
                "(tenant_id, user_id, role_id, source_metadata) " .
                "VALUES (:tenant_id, :user_id, :role_id, CAST(:source_metadata AS jsonb)) " .
                "ON CONFLICT (tenant_id, user_id, role_id) DO NOTHING"
            );
            $stmt->execute([
                ':tenant_id' => $tenantId,
                ':user_id' => $userId,
                ':role_id' => $roleId,
                ':source_metadata' => $metaJson,
            ]);
            return $this->syncUserRoleProjection($pdo, $tenantId, $userId);
        });
    }

    public function revokeRoleFromUser(string $tenantId, string $userId, string $roleId): array
    {
        return $this->withTenantTx($tenantId, function (PDO $pdo) use ($tenantId, $userId, $roleId) {
            $stmt = $pdo->prepare(
                "DELETE FROM {$this->tbl('user_roles')} " .
                "WHERE tenant_id = :tenant_id AND user_id = :user_id AND role_id = :role_id"
            );
            $stmt->execute([
                ':tenant_id' => $tenantId,
                ':user_id' => $userId,
                ':role_id' => $roleId,
            ]);
            $removed = $stmt->rowCount() > 0;
            $projected = $this->syncUserRoleProjection($pdo, $tenantId, $userId);
            return ['removed' => $removed, 'projectedRole' => $projected];
        });
    }

    public function getUserAuthorization(string $tenantId, string $userId): ?array
    {
        return $this->withTenantTx($tenantId, function (PDO $pdo) use ($tenantId, $userId) {
            $userStmt = $pdo->prepare(
                "SELECT tenant_id, id, email, password_hash, role, active, " .
                "display_name, source_metadata, created_at " .
                "FROM {$this->tbl('users')} " .
                "WHERE tenant_id = :tenant_id AND id = :id"
            );
            $userStmt->execute([':tenant_id' => $tenantId, ':id' => $userId]);
            $userRow = $userStmt->fetch(PDO::FETCH_ASSOC);
            if ($userRow === false) {
                return null;
            }
            $user = $this->mapUser($userRow);

            $rolesStmt = $pdo->prepare(
                "SELECT r.tenant_id, r.id, r.name, r.source_metadata " .
                "FROM {$this->tbl('user_roles')} ur " .
                "JOIN {$this->tbl('roles')} r " .
                "  ON r.tenant_id = ur.tenant_id AND r.id = ur.role_id " .
                "WHERE ur.tenant_id = :tenant_id AND ur.user_id = :user_id " .
                "ORDER BY r.id ASC"
            );
            $rolesStmt->execute([':tenant_id' => $tenantId, ':user_id' => $userId]);
            $roles = array_map(
                fn ($r) => [
                    'tenantId' => (string)$r['tenant_id'],
                    'id' => (string)$r['id'],
                    'name' => (string)$r['name'],
                    'sourceMetadata' => $this->decodeMetadata($r['source_metadata'] ?? null),
                ],
                $rolesStmt->fetchAll(PDO::FETCH_ASSOC)
            );

            $permsStmt = $pdo->prepare(
                "SELECT DISTINCT rp.permission_id " .
                "FROM {$this->tbl('user_roles')} ur " .
                "JOIN {$this->tbl('role_permissions')} rp " .
                "  ON rp.tenant_id = ur.tenant_id AND rp.role_id = ur.role_id " .
                "WHERE ur.tenant_id = :tenant_id AND ur.user_id = :user_id " .
                "ORDER BY rp.permission_id ASC"
            );
            $permsStmt->execute([':tenant_id' => $tenantId, ':user_id' => $userId]);
            $permissions = array_map(
                static fn ($r) => (string)$r['permission_id'],
                $permsStmt->fetchAll(PDO::FETCH_ASSOC)
            );

            return [
                'user' => $user,
                'roles' => $roles,
                'permissions' => $permissions,
            ];
        });
    }

    public function hasPermission(string $tenantId, string $userId, string $permissionId): bool
    {
        return $this->withTenantTx($tenantId, function (PDO $pdo) use ($tenantId, $userId, $permissionId) {
            $stmt = $pdo->prepare(
                "SELECT 1 " .
                "FROM {$this->tbl('users')} u " .
                "JOIN {$this->tbl('user_roles')} ur " .
                "  ON ur.tenant_id = u.tenant_id AND ur.user_id = u.id " .
                "JOIN {$this->tbl('role_permissions')} rp " .
                "  ON rp.tenant_id = ur.tenant_id AND rp.role_id = ur.role_id " .
                "WHERE u.tenant_id = :tenant_id " .
                "  AND u.id = :user_id " .
                "  AND u.active = true " .
                "  AND rp.permission_id = :permission_id " .
                "LIMIT 1"
            );
            $stmt->execute([
                ':tenant_id' => $tenantId,
                ':user_id' => $userId,
                ':permission_id' => $permissionId,
            ]);
            return $stmt->fetch(PDO::FETCH_ASSOC) !== false;
        });
    }
}
