<?php

declare(strict_types=1);

namespace Tests\Unit\Infrastructure\Http\Controllers;

use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Database\Eloquent\Model;
use InventoryApp\Infrastructure\Http\Controllers\RfidController;
use InventoryApp\Infrastructure\Http\RequestInterface;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;

class RfidControllerTest extends TestCase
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

        Capsule::schema()->create('rfid_tags', function ($table) {
            $table->string('epc')->primary();
            $table->string('sku');
            $table->string('serial_number');
            $table->string('status')->default('ACTIVE');
            $table->string('created_at')->nullable();
            $table->string('updated_at')->nullable();
        });
    }

    protected function tearDown(): void
    {
        unset($_SERVER['auth.tenant_id']);
        $prop = new ReflectionProperty(Capsule::class, 'instance');
        $prop->setAccessible(true);
        $prop->setValue(null, $this->previousCapsule);
        if ($this->previousResolver !== null) {
            Model::setConnectionResolver($this->previousResolver);
        } else {
            Model::unsetConnectionResolver();
        }
    }

    private function makeBodyRequest(array $body): RequestInterface
    {
        return new class($body) implements RequestInterface {
            public function __construct(private array $body) {}
            public function validate(array $rules): array { return $this->body; }
            public function query(string $key, $default = null) { return $default; }
            public function getBody(): string { return json_encode($this->body); }
        };
    }

    public function testUnauthorizedRequestsReturn403(): void
    {
        $controller = new RfidController();
        $req = $this->makeBodyRequest([]);

        $this->assertSame(403, $controller->list($req, 'tenant-a')->getStatusCode());
        $this->assertSame(403, $controller->assign($req, 'tenant-a')->getStatusCode());
        $this->assertSame(403, $controller->simulateScan($req, 'tenant-a')->getStatusCode());

        $_SERVER['auth.tenant_id'] = 'tenant-b';
        $this->assertSame(403, $controller->list($req, 'tenant-a')->getStatusCode());
    }

    public function testAssignValidationSuccessAndList(): void
    {
        $_SERVER['auth.tenant_id'] = 'tenant-a';
        $controller = new RfidController();

        $this->assertSame(
            400,
            $controller->assign($this->makeBodyRequest(['epc' => 'AABB']), 'tenant-a')->getStatusCode()
        );

        $this->assertSame(
            400,
            $controller->assign($this->makeBodyRequest([
                'epc' => 'NOT-24-HEX',
                'sku' => 'SKU-1',
                'serialNumber' => 'SN-1',
            ]), 'tenant-a')->getStatusCode()
        );

        $validEpc = 'E2000017221101441890ABCD';
        $assignRes = $controller->assign($this->makeBodyRequest([
            'epc' => $validEpc,
            'sku' => 'SKU-1',
            'serialNumber' => 'SN-1',
        ]), 'tenant-a');
        $this->assertSame(201, $assignRes->getStatusCode());

        $listRes = $controller->list($this->makeBodyRequest([]), 'tenant-a');
        $this->assertSame(200, $listRes->getStatusCode());
        $listData = json_decode($listRes->getContent(), true);
        $this->assertCount(1, $listData['tags']);
        $this->assertSame('SN-1', $listData['tags'][0]['serialNumber']);

        $this->assertSame(
            400,
            $controller->simulateScan($this->makeBodyRequest(['locationId' => 'loc-1']), 'tenant-a')->getStatusCode()
        );
    }
}
