<?php

namespace Tests\Unit\Application\Receiving;

use InventoryApp\Application\Receiving\ReceivingService;
use PHPUnit\Framework\TestCase;

class ReceivingServiceTest extends TestCase
{
    public function testApproveInboundScanKeepsTheCallersTenant(): void
    {
        $scan = (new ReceivingService())->approveInboundScan('tenant-42', 'scan-1');

        $this->assertSame('scan-1', $scan->id);
        $this->assertSame('tenant-42', $scan->tenantId);
        $this->assertSame('APPROVED', $scan->status);
    }

    public function testApproveInboundScanRefusesAMissingTenant(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        (new ReceivingService())->approveInboundScan('  ', 'scan-1');
    }
}
