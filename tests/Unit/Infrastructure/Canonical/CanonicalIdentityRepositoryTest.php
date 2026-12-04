<?php

declare(strict_types=1);

namespace Tests\Unit\Infrastructure\Canonical;

use InvalidArgumentException;
use InventoryApp\Infrastructure\Canonical\CanonicalIdentityRepository;
use PDO;
use PDOStatement;
use PHPUnit\Framework\TestCase;

class CanonicalIdentityRepositoryTest extends TestCase
{
    public function testRejectsReservedOrInvalidSchemas(): void
    {
        $pdo = $this->createMock(PDO::class);
        foreach (['public', 'pg_catalog', 'information_schema', '1bad', 'inv;DROP'] as $bad) {
            try {
                new CanonicalIdentityRepository($pdo, $bad);
                $this->fail("Expected InvalidArgumentException for schema {$bad}");
            } catch (InvalidArgumentException $e) {
                $this->assertStringContainsString('Invalid canonical schema name', $e->getMessage());
            }
        }
        $repo = new CanonicalIdentityRepository($pdo, 'inventory');
        $this->assertSame('inventory', $repo->getSchema());
    }

    public function testCreateUserNormalizesEmailAndSetsRls(): void
    {
        $rlsStmt = $this->createMock(PDOStatement::class);
        $rlsStmt->expects($this->once())->method('execute')->with([':tenant_id' => 't-1'])->willReturn(true);

        $insertStmt = $this->createMock(PDOStatement::class);
        $insertStmt->expects($this->once())->method('execute')->with($this->callback(function (array $params) {
            return $params[':email'] === 'alice@example.com'
                && $params[':active'] === 'true'
                && $params[':role'] === 'NONE';
        }))->willReturn(true);
        $insertStmt->method('fetch')->willReturn([
            'tenant_id' => 't-1',
            'id' => 'u-1',
            'email' => 'alice@example.com',
            'password_hash' => '$2b$12$hash',
            'role' => 'NONE',
            'active' => true,
            'display_name' => 'Alice',
            'source_metadata' => '{"legacy":true}',
            'created_at' => '2026-12-03T00:00:00Z',
        ]);

        $pdo = $this->createMock(PDO::class);
        $pdo->expects($this->once())->method('beginTransaction')->willReturn(true);
        $pdo->expects($this->once())->method('commit')->willReturn(true);
        $pdo->method('prepare')->willReturnOnConsecutiveCalls($rlsStmt, $insertStmt);

        $repo = new CanonicalIdentityRepository($pdo, 'inventory');
        $user = $repo->createUser('t-1', 'u-1', '  ALICE@Example.COM ', '$2b$12$hash', 'NONE', true, 'Alice', ['legacy' => true]);

        $this->assertSame('alice@example.com', $user['email']);
        $this->assertTrue($user['active']);
        $this->assertSame(['legacy' => true], $user['sourceMetadata']);
    }

    public function testAssignRoleToUserSyncsMultipleProjection(): void
    {
        $rlsStmt = $this->createMock(PDOStatement::class);
        $rlsStmt->method('execute')->willReturn(true);

        $insStmt = $this->createMock(PDOStatement::class);
        $insStmt->method('execute')->willReturn(true);

        $selStmt = $this->createMock(PDOStatement::class);
        $selStmt->method('execute')->willReturn(true);
        $selStmt->method('fetchAll')->willReturn([
            ['role_id' => 'admin'],
            ['role_id' => 'auditor'],
        ]);

        $updStmt = $this->createMock(PDOStatement::class);
        $updStmt->expects($this->once())->method('execute')->with([
            ':role' => 'MULTIPLE',
            ':tenant_id' => 't-1',
            ':user_id' => 'u-1',
        ])->willReturn(true);

        $pdo = $this->createMock(PDO::class);
        $pdo->expects($this->once())->method('beginTransaction')->willReturn(true);
        $pdo->expects($this->once())->method('commit')->willReturn(true);
        $pdo->method('prepare')->willReturnOnConsecutiveCalls($rlsStmt, $insStmt, $selStmt, $updStmt);

        $repo = new CanonicalIdentityRepository($pdo, 'inventory');
        $projected = $repo->assignRoleToUser('t-1', 'u-1', 'auditor');
        $this->assertSame('MULTIPLE', $projected);
    }

    public function testHasPermissionChecksActiveAndMemberships(): void
    {
        $rlsStmt = $this->createMock(PDOStatement::class);
        $rlsStmt->method('execute')->willReturn(true);

        $permStmt = $this->createMock(PDOStatement::class);
        $permStmt->method('execute')->willReturn(true);
        $permStmt->method('fetch')->willReturn(['?column?' => 1]);

        $preparedSql = [];
        $pdo = $this->createMock(PDO::class);
        $pdo->expects($this->once())->method('beginTransaction')->willReturn(true);
        $pdo->expects($this->once())->method('commit')->willReturn(true);
        $pdo->method('prepare')->willReturnCallback(function (string $sql) use (&$preparedSql, $rlsStmt, $permStmt) {
            $preparedSql[] = $sql;
            return count($preparedSql) === 1 ? $rlsStmt : $permStmt;
        });

        $repo = new CanonicalIdentityRepository($pdo, 'inventory');
        $this->assertTrue($repo->hasPermission('t-1', 'u-1', 'inventory:write'));
        $this->assertStringContainsString('"inventory"."user_roles"', $preparedSql[1]);
        $this->assertStringContainsString('"inventory"."role_permissions"', $preparedSql[1]);
        $this->assertStringContainsString('u.active = true', $preparedSql[1]);
    }
}
