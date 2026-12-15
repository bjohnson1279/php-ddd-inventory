<?php

declare(strict_types=1);

namespace Tests\Unit\Infrastructure\Canonical;

use InventoryApp\Infrastructure\Canonical\CanonicalCatalogStockRepository;
use InventoryApp\Infrastructure\Canonical\CanonicalStockMutationHandler;
use InventoryApp\Infrastructure\Canonical\IdempotencyKeyReuseException;
use InventoryApp\Infrastructure\Canonical\InsufficientStockException;
use InventoryApp\Infrastructure\Canonical\InvalidIdempotencyKeyException;
use InventoryApp\Infrastructure\Canonical\OptimisticConcurrencyException;
use PHPUnit\Framework\TestCase;

class CanonicalStockMutationHandlerTest extends TestCase
{
    private const STOCK = ['tenantId' => 't1', 'variantId' => 'v1', 'sku' => 'SKU-1', 'locationId' => 'loc-1',
        'quantity' => '5', 'allocated' => '0', 'inTransit' => '0', 'version' => 1];

    private function repo(?\Throwable $fail = null, bool $replayed = false): CanonicalCatalogStockRepository
    {
        $repo = $this->createMock(CanonicalCatalogStockRepository::class);
        $answer = function (string $t, string $v, string $l, $q, string $key) use ($fail, $replayed) {
            if ($fail) {
                throw $fail;
            }
            return self::STOCK + ['mutationId' => $key, 'replayed' => $replayed];
        };
        $repo->method('receiveStock')->willReturnCallback($answer);
        $repo->method('dispatchStock')->willReturnCallback($answer);
        $repo->method('findVariantByBarcode')->willReturnCallback(
            fn (string $t, string $v) => $v === 'BC-1' ? ['variantId' => 'v1', 'sku' => 'SKU-1'] : null
        );
        return $repo;
    }

    public function testKeysTenantAndShape(): void
    {
        $h = new CanonicalStockMutationHandler($this->repo());
        $body = ['variantId' => 'v1', 'locationId' => 'loc-1', 'quantity' => 5];
        $ok = $h->mutate('receive', 't1', 'k-1', $body);
        $this->assertSame([200, 'k-1', false, []], [$ok['status'], $ok['body']['mutationId'], $ok['body']['replayed'], $ok['headers']]);
        $this->assertSame(200, $h->mutate('dispatch', 't1', null, $body + ['mutationId' => 'k-2'])['status']);
        $this->assertSame(400, $h->mutate('receive', 't1', 'a', $body + ['mutationId' => 'b'])['status']);
        $this->assertSame(401, $h->mutate('receive', '', 'k', $body)['status']);
        $this->assertSame(403, $h->mutate('receive', 't1', 'k', $body + ['tenantId' => 't2'])['status']);
        $this->assertSame(400, $h->mutate('receive', 't1', 'k', ['quantity' => 1])['status']);
        $this->assertSame(400, $h->mutate('receive', 't1', 'k', ['variantId' => 'v1', 'locationId' => 'l'])['status']);

        $this->assertTrue(CanonicalStockMutationHandler::enabled(['STORAGE_MODE' => ' Canonical ']));
        $this->assertFalse(CanonicalStockMutationHandler::enabled(['DATABASE_URL' => 'pgsql:x']));
    }

    public function testErrorsAndReplayHeader(): void
    {
        $body = ['variantId' => 'v1', 'locationId' => 'loc-1', 'quantity' => 5];
        $cases = [
            [new InvalidIdempotencyKeyException('missing'), 400],
            [new IdempotencyKeyReuseException('reused'), 422],
            [new OptimisticConcurrencyException('stale'), 409],
            [new InsufficientStockException('short'), 409],
            [new \InvalidArgumentException('receive quantity must be positive'), 400],
        ];
        foreach ($cases as [$err, $status]) {
            $this->assertSame($status, (new CanonicalStockMutationHandler($this->repo($err)))->mutate('receive', 't1', 'k', $body)['status']);
        }
        $replay = (new CanonicalStockMutationHandler($this->repo(null, true)))->mutate('receive', 't1', 'k', $body);
        $this->assertSame(['Idempotent-Replayed' => 'true'], $replay['headers']);

        $this->expectException(\RuntimeException::class);
        (new CanonicalStockMutationHandler($this->repo(new \RuntimeException('db down'))))->mutate('receive', 't1', 'k', $body);
    }

    public function testScan(): void
    {
        $h = new CanonicalStockMutationHandler($this->repo());
        $body = ['barcodeValue' => ' BC-1 ', 'context' => 'receiving', 'scannedAmount' => 4, 'locationId' => 'loc-1'];
        $res = $h->scan('t1', 'scan-1', $body);
        $this->assertSame(200, $res['status']);
        $this->assertSame(['APPLIED', 'SKU-1', 4.0, 'scan-1'], [$res['body']['status'], $res['body']['matchedSku'], $res['body']['quantityChange'], $res['body']['referenceId']]);
        $pos = $h->scan('t1', null, ['context' => 'POS', 'mutationId' => 's-2'] + $body);
        $this->assertSame(-4.0, $pos['body']['quantityChange']);
        $this->assertSame(404, $h->scan('t1', 'k', ['barcodeValue' => 'BC-404'] + $body)['status']);
        $this->assertSame(400, $h->scan('t1', 'k', ['barcodeValue' => ''] + $body)['status']);
        $this->assertSame(400, $h->scan('t1', 'k', ['context' => 'cycle_count'] + $body)['status']);
        $this->assertSame(400, $h->scan('t1', 'k', ['scannedAmount' => null] + $body)['status']);
        $this->assertSame(403, $h->scan('t1', 'k', ['tenantId' => 't9'] + $body)['status']);
        $this->assertSame(400, $h->scan('t1', 'a', ['mutationId' => 'b'] + $body)['status']);
        $replay = (new CanonicalStockMutationHandler($this->repo(null, true)))->scan('t1', 'k', $body);
        $this->assertSame('REPLAYED', $replay['body']['status']);
    }
}
