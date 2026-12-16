<?php

declare(strict_types=1);

namespace Tests\Unit\Infrastructure\Http\Controllers;

use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Database\Eloquent\Model;
use InventoryApp\Infrastructure\Http\Controllers\WebhookSubscriptionController;
use InventoryApp\Infrastructure\Http\RequestInterface;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;

class WebhookSubscriptionControllerTest extends TestCase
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

        Capsule::schema()->create('webhook_subscriptions', function ($table) {
            $table->string('id')->primary();
            $table->string('tenant_id');
            $table->string('target_url');
            $table->string('secret');
            $table->text('event_types');
            $table->boolean('is_active')->default(true);
            $table->timestamps();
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

    private function makeRequest(array $validated): RequestInterface
    {
        return new class($validated) implements RequestInterface {
            public function __construct(private array $validated) {}
            public function validate(array $rules): array { return $this->validated; }
            public function query(string $key, $default = null) { return $default; }
        };
    }

    public function testCreateListUpdateAndDeleteWebhookSubscription(): void
    {
        $controller = new WebhookSubscriptionController();

        $createRes = $controller->create($this->makeRequest([
            'targetUrl' => 'https://example.com/hook',
            'secret' => 'whsec_123',
            'eventTypes' => ['StockReceived', 'StockDispatched'],
        ]), 'tenant-1');
        $this->assertSame(201, $createRes->getStatusCode());
        $createData = json_decode($createRes->getContent(), true);
        $id = $createData['id'];
        $this->assertTrue($createData['isActive']);

        $listRes = $controller->list($this->makeRequest([]), 'tenant-1');
        $this->assertSame(200, $listRes->getStatusCode());
        $this->assertCount(1, json_decode($listRes->getContent(), true));
        $this->assertCount(0, json_decode($controller->list($this->makeRequest([]), 'tenant-2')->getContent(), true));

        $this->assertSame(
            404,
            $controller->update($this->makeRequest(['isActive' => false]), 'tenant-2', $id)->getStatusCode()
        );

        $updateRes = $controller->update($this->makeRequest([
            'targetUrl' => 'https://example.com/hook-v2',
            'secret' => 'whsec_456',
            'eventTypes' => ['StockReceived'],
            'isActive' => false,
        ]), 'tenant-1', $id);
        $this->assertSame(200, $updateRes->getStatusCode());
        $updateData = json_decode($updateRes->getContent(), true);
        $this->assertSame('https://example.com/hook-v2', $updateData['targetUrl']);
        $this->assertFalse($updateData['isActive']);

        $this->assertSame(404, $controller->delete($this->makeRequest([]), 'tenant-2', $id)->getStatusCode());

        $this->assertSame(204, $controller->delete($this->makeRequest([]), 'tenant-1', $id)->getStatusCode());
        $this->assertCount(0, json_decode($controller->list($this->makeRequest([]), 'tenant-1')->getContent(), true));
    }
}
