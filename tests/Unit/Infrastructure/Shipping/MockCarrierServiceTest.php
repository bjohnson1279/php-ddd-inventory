<?php

declare(strict_types=1);

namespace Tests\Unit\Infrastructure\Shipping;

use InventoryApp\Infrastructure\Shipping\MockCarrierService;
use PHPUnit\Framework\TestCase;

class MockCarrierServiceTest extends TestCase
{
    public function testFetchRatesCalculatesRegionalAndCrossCountryDistances(): void
    {
        $service = new MockCarrierService();

        $eastLocal = $service->fetchRates('SKU-ABC', 2, '10001 New York, NY', 'WH-EAST-1');
        $westLocal = $service->fetchRates('SKU-ABC', 2, 'Los Angeles, CA 90210', 'WH-WEST-1');
        $centralLocal = $service->fetchRates('SKU-ABC', 2, 'Chicago, IL 60601', 'WH-CENTRAL-1');
        $eastToWest = $service->fetchRates('SKU-ABC', 2, 'Los Angeles, CA', 'WH-EAST-1');
        $westToEast = $service->fetchRates('SKU-ABC', 2, 'New York, NY', 'WH-WEST-1');
        $defaultRoute = $service->fetchRates('SKU-ABC', 0, 'Miami, FL', null);

        $this->assertCount(4, $eastLocal);
        $this->assertSame($eastLocal[0]->rateCents, $westLocal[0]->rateCents);
        $this->assertSame($eastLocal[0]->rateCents, $centralLocal[0]->rateCents);
        $this->assertGreaterThan($eastLocal[0]->rateCents, $eastToWest[0]->rateCents);
        $this->assertSame($eastToWest[0]->rateCents, $westToEast[0]->rateCents);
        $this->assertSame(5, $eastToWest[0]->estimatedDays);
        $this->assertSame(2, $eastLocal[0]->estimatedDays);
        $this->assertGreaterThan(0, $defaultRoute[0]->rateCents);
    }

    public function testGenerateLabelFormatsTrackingNumbersForEachCarrierAndFallback(): void
    {
        $service = new MockCarrierService();

        $ups = $service->generateLabel('SKU-1', 1, '10001 NY', 'UPS Ground', 'WH-EAST');
        $this->assertStringStartsWith('1Z999AA1012345', $ups->trackingNumber);
        $this->assertStringContainsString($ups->trackingNumber, $ups->labelUrl);

        $fedex = $service->generateLabel('SKU-1', 1, '10001 NY', 'FedEx Express', 'WH-EAST');
        $this->assertStringStartsWith('99', $fedex->trackingNumber);
        $this->assertStringEndsWith('7712', $fedex->trackingNumber);

        $usps = $service->generateLabel('SKU-1', 1, '10001 NY', 'USPS Priority', 'WH-EAST');
        $this->assertStringStartsWith('94001118995632', $usps->trackingNumber);

        $dhl = $service->generateLabel('SKU-1', 1, '10001 NY', 'DHL Worldwide', 'WH-EAST');
        $this->assertStringStartsWith('TRACK-', $dhl->trackingNumber);

        $fallback = $service->generateLabel('SKU-1', 1, '10001 NY', 'Unknown Carrier', 'WH-EAST');
        $this->assertStringStartsWith('TRACK-', $fallback->trackingNumber);
        $this->assertSame($ups->rateCents, $fallback->rateCents);
    }
}
