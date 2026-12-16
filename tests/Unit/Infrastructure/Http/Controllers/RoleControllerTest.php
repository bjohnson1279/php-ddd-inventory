<?php

declare(strict_types=1);

namespace Tests\Unit\Infrastructure\Http\Controllers;

use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Database\Eloquent\Model;
use InventoryApp\Infrastructure\Http\Controllers\RoleController;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;

class RoleControllerTest extends TestCase
{
    private $previousCapsule;
    private $previousResolver;

    protected function setUp(): void
    {
        $prop = new ReflectionProperty(Capsule::class, 'instance');
        $prop->setAccessible(true);
        $this->previousCapsule = $prop->getValue();
        $this->previousResolver = Model::getConnectionResolver();

        $capsule = new Capsule();
        $capsule->addConnection([
            'driver' => 'sqlite',
            'database' => ':memory:',
            'prefix' => '',
        ]);
        $capsule->setAsGlobal();
        $capsule->bootEloquent();

        Capsule::schema()->create('roles', function ($table) {
            $table->string('id')->primary();
            $table->string('name');
        });
        Capsule::schema()->create('role_permissions', function ($table) {
            $table->string('role_id');
            $table->string('permission');
        });
        Capsule::schema()->create('user_roles', function ($table) {
            $table->string('user_id');
            $table->string('role_id');
        });
    }

    protected function tearDown(): void
    {
        $prop = new ReflectionProperty(Capsule::class, 'instance');
        $prop->setAccessible(true);
        $prop->setValue(null, $this->previousCapsule);
        if ($this->previousResolver !== null) {
            Model::setConnectionResolver($this->previousResolver);
        } else {
            Model::unsetConnectionResolver();
        }
    }

    private function makeRequest(array $payload)
    {
        return new class($payload) {
            public function __construct(private array $payload) {}
            public function input(?string $key = null, $default = null)
            {
                if ($key === null) {
                    return $this->payload;
                }
                return $this->payload[$key] ?? $default;
            }
        };
    }

    public function testCreateListUpdateAndDeleteCustomRoleLifecycle(): void
    {
        $controller = new RoleController();

        $badReq = $this->makeRequest(['_auth_tenant_id' => 't1', 'name' => '   ']);
        $this->assertSame(400, $controller->createCustomRole($badReq)->getStatusCode());

        $createReq = $this->makeRequest([
            '_auth_tenant_id' => 't1',
            'name' => 'Shift Lead',
            'description' => 'Warehouse shift lead',
            'permissionIds' => ['stock:read', 'stock:write'],
        ]);
        $createRes = $controller->createCustomRole($createReq);
        $this->assertSame(201, $createRes->getStatusCode());
        $createData = json_decode($createRes->getContent(), true);
        $roleId = $createData['data']['id'];
        $this->assertStringStartsWith('custom_t1_', $roleId);

        $listRes = $controller->listRoles($this->makeRequest(['_auth_tenant_id' => 't1']));
        $this->assertSame(200, $listRes->getStatusCode());
        $listData = json_decode($listRes->getContent(), true);
        $ids = array_column($listData['data'], 'id');
        $this->assertContains('admin', $ids);
        $this->assertSame(1, Capsule::table('roles')->where('id', $roleId)->count());

        $unauthUpdate = $controller->updateRolePermissions(
            $this->makeRequest(['_auth_tenant_id' => 't2', 'permissionIds' => ['stock:read']]),
            $roleId
        );
        $this->assertSame(400, $unauthUpdate->getStatusCode());

        $okUpdate = $controller->updateRolePermissions(
            $this->makeRequest(['_auth_tenant_id' => 't1', 'permissionIds' => ['stock:read', 'reports:view']]),
            $roleId
        );
        $this->assertSame(200, $okUpdate->getStatusCode());
        $this->assertSame(2, Capsule::table('role_permissions')->where('role_id', $roleId)->count());

        $this->assertSame(
            400,
            $controller->deleteCustomRole($this->makeRequest(['_auth_tenant_id' => 't2']), $roleId)->getStatusCode()
        );

        Capsule::table('user_roles')->insert(['user_id' => 'u-1', 'role_id' => $roleId]);
        $this->assertSame(
            400,
            $controller->deleteCustomRole($this->makeRequest(['_auth_tenant_id' => 't1']), $roleId)->getStatusCode()
        );

        Capsule::table('user_roles')->where('role_id', $roleId)->delete();
        $this->assertSame(
            200,
            $controller->deleteCustomRole($this->makeRequest(['_auth_tenant_id' => 't1']), $roleId)->getStatusCode()
        );
        $this->assertSame(0, Capsule::table('roles')->where('id', $roleId)->count());
    }
}
