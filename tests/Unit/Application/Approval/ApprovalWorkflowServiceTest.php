<?php

declare(strict_types=1);

namespace Tests\Unit\Application\Approval;

use Exception;
use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Database\Schema\Blueprint;
use InventoryApp\Application\Approval\ApprovalWorkflowService;
use InventoryApp\Domain\Shared\Events\EventDispatcher;
use InventoryApp\Infrastructure\Models\ApprovalDecisionModel;
use InventoryApp\Infrastructure\Models\ApprovalRequestModel;
use InventoryApp\Infrastructure\Models\ApprovalWorkflowModel;
use PHPUnit\Framework\TestCase;

class ApprovalWorkflowServiceTest extends TestCase
{
    private ApprovalWorkflowService $service;

    protected function setUp(): void
    {
        $capsule = new Capsule();
        $capsule->addConnection([
            'driver' => 'sqlite',
            'database' => ':memory:',
            'prefix' => '',
        ]);
        $capsule->setAsGlobal();
        $capsule->bootEloquent();

        $schema = Capsule::schema();
        $schema->create('approval_workflows', function (Blueprint $table) {
            $table->string('id')->primary();
            $table->string('tenant_id');
            $table->string('name');
            $table->string('trigger_event');
            $table->text('config');
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });
        $schema->create('approval_requests', function (Blueprint $table) {
            $table->string('id')->primary();
            $table->string('tenant_id');
            $table->string('workflow_id');
            $table->string('reference_type');
            $table->string('reference_id');
            $table->string('requester_id');
            $table->string('status');
            $table->integer('current_step')->default(0);
            $table->text('payload');
            $table->timestamp('expires_at')->nullable();
            $table->timestamps();
        });
        $schema->create('approval_decisions', function (Blueprint $table) {
            $table->string('id')->primary();
            $table->string('request_id');
            $table->integer('step_index');
            $table->string('decider_id');
            $table->string('decision');
            $table->text('notes')->nullable();
            $table->timestamp('decided_at');
        });

        $this->service = new ApprovalWorkflowService($this->createMock(EventDispatcher::class));
    }

    private function seedWorkflow(string $id, string $tenantId, bool $isActive = true): void
    {
        ApprovalWorkflowModel::create([
            'id' => $id,
            'tenant_id' => $tenantId,
            'name' => 'High Value PO Approval',
            'trigger_event' => 'PURCHASE_ORDER_CREATED',
            'is_active' => $isActive,
            'config' => [
                'thresholds' => [
                    ['field' => 'amount', 'operator' => '>=', 'value' => 1000],
                ],
                'steps' => [
                    ['approverRoles' => ['manager'], 'requiredCount' => 1, 'timeoutHours' => 24],
                    ['approverRoles' => ['director'], 'requiredCount' => 1, 'timeoutHours' => 48],
                ],
            ],
        ]);
    }

    public function testEvaluateAndInterceptReturnsFalseWhenMissingOrInactiveOrBelowThreshold(): void
    {
        $resMissing = $this->service->evaluateAndIntercept('t1', 'PURCHASE_ORDER_CREATED', 'PO', 'po-1', 'u1', ['amount' => 5000]);
        $this->assertFalse($resMissing['intercepted']);

        $this->seedWorkflow('wf-inactive', 't1', false);
        $resInactive = $this->service->evaluateAndIntercept('t1', 'PURCHASE_ORDER_CREATED', 'PO', 'po-1', 'u1', ['amount' => 5000]);
        $this->assertFalse($resInactive['intercepted']);

        ApprovalWorkflowModel::where('id', 'wf-inactive')->update(['is_active' => true]);
        $resBelow = $this->service->evaluateAndIntercept('t1', 'PURCHASE_ORDER_CREATED', 'PO', 'po-1', 'u1', ['amount' => 250]);
        $this->assertFalse($resBelow['intercepted']);
    }

    public function testEvaluateInterceptMultiStepApproveAndListPending(): void
    {
        $this->seedWorkflow('wf-1', 't1', true);

        $intercept = $this->service->evaluateAndIntercept('t1', 'PURCHASE_ORDER_CREATED', 'PO', 'po-99', 'req-1', ['amount' => 2500]);
        $this->assertTrue($intercept['intercepted']);
        $requestId = $intercept['requestId'];

        // Unfiltered pending list
        $allPending = $this->service->listPendingRequests('t1');
        $this->assertCount(1, $allPending);

        // Filtered by role: manager sees step 0, director does not yet
        $this->assertCount(1, $this->service->listPendingRequests('t1', ['manager']));
        $this->assertCount(0, $this->service->listPendingRequests('t1', ['director']));

        // Step 0 approval advances to step 1 (still PENDING)
        $step0 = $this->service->processDecision('t1', $requestId, 'mgr-1', 'APPROVED', 'Looks good');
        $this->assertSame('PENDING', $step0['status']);
        $this->assertSame('PO', $step0['referenceType']);
        $this->assertSame('po-99', $step0['referenceId']);

        // Now director sees step 1, manager does not
        $this->assertCount(0, $this->service->listPendingRequests('t1', ['manager']));
        $this->assertCount(1, $this->service->listPendingRequests('t1', ['director']));

        // Step 1 approval completes workflow (APPROVED)
        $step1 = $this->service->processDecision('t1', $requestId, 'dir-1', 'APPROVED', 'Final sign-off');
        $this->assertSame('APPROVED', $step1['status']);
        $this->assertSame(2, ApprovalDecisionModel::where('request_id', $requestId)->count());
        $this->assertCount(0, $this->service->listPendingRequests('t1'));
    }

    public function testProcessDecisionRejectAndNotFound(): void
    {
        $this->seedWorkflow('wf-2', 't1', true);
        $intercept = $this->service->evaluateAndIntercept('t1', 'PURCHASE_ORDER_CREATED', 'PO', 'po-100', 'req-1', ['amount' => 1500]);

        $rejected = $this->service->processDecision('t1', $intercept['requestId'], 'mgr-1', 'REJECTED', 'Over budget');
        $this->assertSame('REJECTED', $rejected['status']);

        $this->expectException(Exception::class);
        $this->expectExceptionMessage('Approval request missing-id not found.');
        $this->service->processDecision('t1', 'missing-id', 'mgr-1', 'APPROVED');
    }

    public function testCheckExpiredRequestsEscalatesStaleRequests(): void
    {
        $this->seedWorkflow('wf-3', 't1', true);

        ApprovalRequestModel::create([
            'id' => 'req-stale',
            'tenant_id' => 't1',
            'workflow_id' => 'wf-3',
            'reference_type' => 'PO',
            'reference_id' => 'po-stale',
            'requester_id' => 'u1',
            'status' => 'PENDING',
            'current_step' => 0,
            'payload' => ['amount' => 3000],
            'expires_at' => new \DateTimeImmutable('-2 hours'),
        ]);

        $count = $this->service->checkExpiredRequests();
        $this->assertSame(1, $count);

        $updated = ApprovalRequestModel::find('req-stale');
        $this->assertSame('ESCALATED', $updated->status);
        $this->assertSame(1, $updated->current_step);
        $this->assertNotNull($updated->expires_at);
    }
}
