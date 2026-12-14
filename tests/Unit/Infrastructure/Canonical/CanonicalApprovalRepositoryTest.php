<?php

declare(strict_types=1);

namespace Tests\Unit\Infrastructure\Canonical;

use InventoryApp\Infrastructure\Canonical\ApprovalConflictException;
use InventoryApp\Infrastructure\Canonical\ApprovalForbiddenException;
use InventoryApp\Infrastructure\Canonical\ApprovalNotFoundException;
use InventoryApp\Infrastructure\Canonical\CanonicalApprovalRepository;
use InventoryApp\Infrastructure\Http\Controllers\CanonicalApprovalController;
use InvalidArgumentException;
use PDO;
use PHPUnit\Framework\TestCase;

/**
 * Validation and HTTP-mapping checks only. Real isolation under forced RLS, a NOBYPASSRLS role and
 * a process restart is proven by the parent repository's tests/harness/test_canonical_approvals.py
 * against PostgreSQL 16.
 */
class CanonicalApprovalRepositoryTest extends TestCase
{
    private const STEPS = [
        ['approverRoles' => ['MANAGER'], 'requiredCount' => 1, 'timeoutHours' => 24],
        ['approverRoles' => ['FINANCE'], 'requiredCount' => 1, 'timeoutHours' => 0],
    ];

    public function testConfigIsNormalizedAndMalformedConfigRejected(): void
    {
        $this->assertSame(
            ['thresholds' => [], 'steps' => [['approverRoles' => ['M'], 'requiredCount' => 1, 'timeoutHours' => 0]]],
            CanonicalApprovalRepository::normalizeConfig('{"steps":[{"approverRoles":["M"]}]}')
        );
        $bad = [
            [], ['steps' => []], ['steps' => [['approverRoles' => []]]],
            ['steps' => [['approverRoles' => ['M'], 'requiredCount' => 0]]],
            ['steps' => self::STEPS, 'thresholds' => [['field' => 'x', 'operator' => '~', 'value' => 1]]],
        ];
        foreach ($bad as $config) {
            try {
                CanonicalApprovalRepository::normalizeConfig($config);
                $this->fail('expected InvalidArgumentException for ' . json_encode($config));
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function testThresholdsAreAndedAndNeedNumbers(): void
    {
        $config = ['thresholds' => [['field' => 'totalValueCents', 'operator' => '>=', 'value' => 100000]], 'steps' => self::STEPS];
        $this->assertTrue(CanonicalApprovalRepository::thresholdsMet($config, ['totalValueCents' => 100000]));
        $this->assertFalse(CanonicalApprovalRepository::thresholdsMet($config, ['totalValueCents' => 99999]));
        $this->assertFalse(CanonicalApprovalRepository::thresholdsMet($config, ['totalValueCents' => '250000']));
        $this->assertTrue(CanonicalApprovalRepository::thresholdsMet(['thresholds' => [], 'steps' => self::STEPS], []));
    }

    public function testDecisionAliases(): void
    {
        $this->assertSame('APPROVED', CanonicalApprovalRepository::normalizeDecision('approve'));
        $this->assertSame('REJECTED', CanonicalApprovalRepository::normalizeDecision('REJECTED'));
        $this->expectException(InvalidArgumentException::class);
        CanonicalApprovalRepository::normalizeDecision('MAYBE');
    }

    public function testDeciderMustHoldOneOfTheStepRoles(): void
    {
        $step = ['approverRoles' => ['WAREHOUSE_MANAGER', ' Finance '], 'requiredCount' => 1, 'timeoutHours' => 0];
        $this->assertTrue(CanonicalApprovalRepository::deciderHoldsStepRole($step, ['warehouse_manager']));
        $this->assertTrue(CanonicalApprovalRepository::deciderHoldsStepRole($step, ['viewer', 'FINANCE']));
        $this->assertFalse(CanonicalApprovalRepository::deciderHoldsStepRole($step, ['admin']), 'admin is not implicitly an approver');
        $this->assertFalse(CanonicalApprovalRepository::deciderHoldsStepRole($step, ['', 42]));
        $this->assertFalse(CanonicalApprovalRepository::deciderHoldsStepRole($step, []));
        $this->assertFalse(CanonicalApprovalRepository::deciderHoldsStepRole(null, ['MANAGER']));
    }

    public function testRejectsReservedSchema(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new CanonicalApprovalRepository($this->createMock(PDO::class), 'public');
    }

    public function testControllerTakesTenantAndDeciderFromTheTokenAndMapsErrors(): void
    {
        $repo = $this->createMock(CanonicalApprovalRepository::class);
        $repo->expects($this->once())->method('decide')
            ->with('t1', 'ar-1', 'u-mgr', ['Manager'], 'APPROVED', null)
            ->willReturn(['id' => 'ar-1', 'status' => 'PENDING']);
        $ctl = new CanonicalApprovalController($repo);

        $this->assertSame(403, $ctl->createWorkflow('t1', 'u1', ['tenantId' => 't2'])->getStatusCode());
        $this->assertSame(401, $ctl->decide('t1', null, ['Manager'], 'ar-1', ['decision' => 'APPROVED'])->getStatusCode());
        $this->assertSame(200, $ctl->decide('t1', 'u-mgr', ['Manager'], 'ar-1', ['decision' => 'APPROVED', 'userId' => 'spoof', 'roles' => ['FINANCE']])->getStatusCode());

        foreach ([
            [new ApprovalNotFoundException('x'), 404],
            [new ApprovalConflictException('x'), 409],
            [new ApprovalForbiddenException('x'), 403],
            [new InvalidArgumentException('x'), 400],
        ] as [$error, $status]) {
            $failing = $this->createMock(CanonicalApprovalRepository::class);
            $failing->method('decide')->willThrowException($error);
            $this->assertSame($status, (new CanonicalApprovalController($failing))->decide('t1', 'u', [], 'ar-1', [])->getStatusCode());
        }

        $none = $this->createMock(CanonicalApprovalRepository::class);
        $none->method('openRequest')->willReturn(null);
        $res = (new CanonicalApprovalController($none))->openRequest('t1', 'u', ['triggerEvent' => 'e', 'referenceType' => 'PO', 'referenceId' => '1']);
        $this->assertSame([200, '{"intercepted":false}'], [$res->getStatusCode(), $res->getContent()]);
    }
}
