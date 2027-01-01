<?php

declare(strict_types=1);

namespace Tests\Unit\Infrastructure\Canonical;

use InvalidArgumentException;
use InventoryApp\Infrastructure\Canonical\CanonicalCatalogStockRepository;
use InventoryApp\Infrastructure\Canonical\CanonicalHttpHandler;
use InventoryApp\Infrastructure\Canonical\CanonicalIdentityRepository;
use InventoryApp\Infrastructure\Canonical\CanonicalJournalsOutboxRepository;
use InventoryApp\Infrastructure\Canonical\CanonicalStorageRuntime;
use PHPUnit\Framework\TestCase;

class CanonicalStorageRuntimeTest extends TestCase
{
    public function testLoadConfigDefaultsAndValidation(): void
    {
        $def = CanonicalStorageRuntime::loadConfig([]);
        $this->assertSame('legacy', $def['storageMode']);
        $this->assertFalse($def['isCanonical']);
        $this->assertSame('inventory', $def['schema']);

        $defPg = CanonicalStorageRuntime::loadConfig(['DATABASE_URL' => 'postgresql://u:p@localhost:5432/db']);
        $this->assertSame('canonical', $defPg['storageMode']);
        $this->assertTrue($defPg['isCanonical']);

        $explicitLegacy = CanonicalStorageRuntime::loadConfig([
            'STORAGE_MODE' => 'legacy',
            'DATABASE_URL' => 'postgresql://u:p@localhost:5432/db',
        ]);
        $this->assertSame('legacy', $explicitLegacy['storageMode']);

        try {
            CanonicalStorageRuntime::loadConfig(['STORAGE_MODE' => 'invalid']);
            $this->fail('Expected InvalidArgumentException');
        } catch (InvalidArgumentException $e) {
            $this->assertStringContainsString('Unsupported STORAGE_MODE', $e->getMessage());
        }

        try {
            CanonicalStorageRuntime::loadConfig(['STORAGE_MODE' => 'canonical']);
            $this->fail('Expected InvalidArgumentException');
        } catch (InvalidArgumentException $e) {
            $this->assertStringContainsString('CANONICAL_DATABASE_URL', $e->getMessage());
        }

        try {
            CanonicalStorageRuntime::loadConfig([
                'STORAGE_MODE' => 'canonical',
                'CANONICAL_DATABASE_URL' => 'postgresql://u:p@localhost:5432/db',
                'CANONICAL_SCHEMA' => 'public',
            ]);
            $this->fail('Expected InvalidArgumentException');
        } catch (InvalidArgumentException $e) {
            $this->assertStringContainsString('Invalid CANONICAL_SCHEMA', $e->getMessage());
        }

        $valid = CanonicalStorageRuntime::loadConfig([
            'STORAGE_MODE' => 'canonical',
            'CANONICAL_DATABASE_URL' => 'postgresql://u:p@localhost:5432/db',
            'CANONICAL_SCHEMA' => 'inventory',
        ]);
        $this->assertTrue($valid['isCanonical']);
        $this->assertSame('inventory', $valid['schema']);
    }

    public function testHttpHandlerHasNoDefaultJwtSecret(): void
    {
        $original = getenv('JWT_SECRET');
        $token = CanonicalHttpHandler::encodeHs256Jwt(
            ['tenantId' => 'tenant-alpha', 'sub' => 'u-1', 'exp' => time() + 3600],
            'fallback-jwt-secret-key-123!'
        );

        try {
            foreach (['JWT_SECRET', 'JWT_SECRET=', 'JWT_SECRET=   '] as $missing) {
                putenv($missing);
                try {
                    CanonicalHttpHandler::handle(
                        'GET',
                        '/api/v1/canonical/status',
                        ['Authorization' => "Bearer {$token}"],
                        [],
                        null,
                        []
                    );
                    $this->fail('A token was checked without a configured key');
                } catch (\RuntimeException $e) {
                    $this->assertStringContainsString('JWT_SECRET environment variable is not set', $e->getMessage());
                }
            }
        } finally {
            putenv($original === false ? 'JWT_SECRET' : "JWT_SECRET={$original}");
        }
    }

    public function testHttpHandlerEnforcesJwtTenantAndStorageMode(): void
    {
        putenv('JWT_SECRET=php-canonical-test-secret');
        $token = CanonicalHttpHandler::encodeHs256Jwt(
            ['tenantId' => 'tenant-alpha', 'sub' => 'u-1', 'exp' => time() + 3600],
            'php-canonical-test-secret'
        );

        // Missing token -> 401
        $r401 = CanonicalHttpHandler::handle('GET', '/api/v1/canonical/status', [], [], null, []);
        $this->assertSame(401, $r401['status']);

        // Mismatch -> 403
        $r403 = CanonicalHttpHandler::handle(
            'GET',
            '/api/v1/canonical/status',
            ['Authorization' => "Bearer {$token}", 'X-Tenant-Id' => 'tenant-beta'],
            [],
            null,
            []
        );
        $this->assertSame(403, $r403['status']);

        // Legacy -> 503
        $r503 = CanonicalHttpHandler::handle(
            'GET',
            '/api/v1/canonical/status',
            ['Authorization' => "Bearer {$token}"],
            [],
            null,
            ['STORAGE_MODE' => 'legacy']
        );
        $this->assertSame(503, $r503['status']);

        // Canonical -> 200
        $runtime = $this->createMock(CanonicalStorageRuntime::class);
        $identity = $this->createMock(CanonicalIdentityRepository::class);
        $identity->method('hasPermission')->with('tenant-alpha', 'u-1', 'inventory:write')->willReturn(true);
        $runtime->identity = $identity;
        $runtime->catalogStock = $this->createMock(CanonicalCatalogStockRepository::class);
        $runtime->journalsOutbox = $this->createMock(CanonicalJournalsOutboxRepository::class);

        $env = [
            'STORAGE_MODE' => 'canonical',
            'CANONICAL_DATABASE_URL' => 'postgresql://u:p@localhost:5432/db',
            'CANONICAL_SCHEMA' => 'inventory',
        ];

        $r200 = CanonicalHttpHandler::handle(
            'GET',
            '/api/v1/canonical/status',
            ['Authorization' => "Bearer {$token}"],
            [],
            $runtime,
            $env
        );
        $this->assertSame(200, $r200['status']);
        $this->assertSame(['storageMode' => 'canonical', 'canonicalSchema' => 'inventory'], $r200['body']);

        $rPerm = CanonicalHttpHandler::handle(
            'GET',
            '/api/v1/canonical/identity/users/u-1/permissions/inventory:write',
            ['Authorization' => "Bearer {$token}"],
            [],
            $runtime,
            $env
        );
        $this->assertSame(200, $rPerm['status']);
        $this->assertTrue($rPerm['body']['allowed']);
    }
}
