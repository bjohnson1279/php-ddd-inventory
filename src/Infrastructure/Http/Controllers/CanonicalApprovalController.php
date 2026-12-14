<?php

declare(strict_types=1);

namespace InventoryApp\Infrastructure\Http\Controllers;

use InventoryApp\Infrastructure\Canonical\ApprovalConflictException;
use InventoryApp\Infrastructure\Canonical\ApprovalForbiddenException;
use InventoryApp\Infrastructure\Canonical\ApprovalNotFoundException;
use InventoryApp\Infrastructure\Canonical\CanonicalApprovalRepository;
use InventoryApp\Infrastructure\Http\Response;

/**
 * Approval routes for STORAGE_MODE=canonical. Workflows, requests and decisions persist to the
 * shared inventory.approval_* tables (migration 0006) under forced RLS, so pending approvals
 * survive a restart and are visible to every backend.
 *
 * The router passes the tenant and user from the verified token. A tenantId in the body is never
 * used to choose where anything is written; one that names another tenant is refused with 403.
 * The requester or decider is always the token's user, never a body field.
 */
class CanonicalApprovalController
{
    public function __construct(private CanonicalApprovalRepository $repo)
    {
    }

    private function denied(string $tenantId, array $input = [], ?string $userId = '-'): ?Response
    {
        if (trim($tenantId) === '') {
            return new Response(['error' => 'Invalid or missing authenticated tenant context'], 401);
        }
        $claimed = $input['tenantId'] ?? $input['tenant_id'] ?? null;
        if ($claimed !== null && $claimed !== '' && $claimed !== $tenantId) {
            return new Response(['error' => 'Tenant ID mismatch'], 403);
        }
        if ($userId === null || trim($userId) === '') {
            return new Response(['error' => 'Token has no subject'], 401);
        }
        return null;
    }

    private function run(callable $fn, string $fallback, int $okStatus = 200): Response
    {
        try {
            return new Response($fn(), $okStatus);
        } catch (ApprovalNotFoundException $e) {
            return new Response(['error' => $e->getMessage()], 404);
        } catch (ApprovalConflictException $e) {
            return new Response(['error' => $e->getMessage()], 409);
        } catch (ApprovalForbiddenException $e) {
            return new Response(['error' => $e->getMessage()], 403);
        } catch (\InvalidArgumentException $e) {
            return new Response(['error' => $e->getMessage()], 400);
        } catch (\Throwable $e) {
            return new Response(['error' => $fallback], 500);
        }
    }

    private static function str(array $input, string $key): string
    {
        return isset($input[$key]) && (is_string($input[$key]) || is_int($input[$key])) ? (string)$input[$key] : '';
    }

    public function listWorkflows(string $tenantId): Response
    {
        return $this->denied($tenantId)
            ?? $this->run(fn () => $this->repo->listWorkflows($tenantId), 'Failed to list approval workflows');
    }

    public function createWorkflow(string $tenantId, ?string $userId, array $input): Response
    {
        return $this->denied($tenantId, $input, $userId) ?? $this->run(
            fn () => $this->repo->createWorkflow(
                $tenantId,
                self::str($input, 'name'),
                self::str($input, 'triggerEvent'),
                $input['config'] ?? null,
                array_key_exists('isActive', $input) ? (bool)$input['isActive'] : true,
                $userId
            ),
            'Failed to create approval workflow',
            201
        );
    }

    public function updateWorkflow(string $tenantId, string $workflowId, array $input): Response
    {
        return $this->denied($tenantId, $input) ?? $this->run(
            fn () => $this->repo->updateWorkflow(
                $tenantId,
                $workflowId,
                isset($input['name']) && is_string($input['name']) ? $input['name'] : null,
                $input['config'] ?? null
            ),
            'Failed to update approval workflow'
        );
    }

    public function toggleWorkflow(string $tenantId, string $workflowId): Response
    {
        return $this->denied($tenantId)
            ?? $this->run(fn () => $this->repo->toggleWorkflow($tenantId, $workflowId), 'Failed to update approval workflow');
    }

    /** 201 with the request when an active workflow applies, else 200 {intercepted: false}. */
    public function openRequest(string $tenantId, ?string $userId, array $input): Response
    {
        if ($denied = $this->denied($tenantId, $input, $userId)) {
            return $denied;
        }
        $payload = $input['payload'] ?? [];
        if (!is_array($payload)) {
            return new Response(['error' => 'payload must be an object'], 400);
        }
        try {
            $request = $this->repo->openRequest(
                $tenantId,
                (string)$userId,
                self::str($input, 'triggerEvent'),
                self::str($input, 'referenceType'),
                self::str($input, 'referenceId'),
                $payload
            );
        } catch (\Throwable $e) {
            return $this->run(static function () use ($e) {
                throw $e;
            }, 'Failed to open approval request');
        }
        return $request === null
            ? new Response(['intercepted' => false], 200)
            : new Response($request, 201);
    }

    public function listPending(string $tenantId): Response
    {
        return $this->denied($tenantId)
            ?? $this->run(fn () => $this->repo->listPending($tenantId), 'Failed to list approval requests');
    }

    public function getRequest(string $tenantId, string $requestId): Response
    {
        return $this->denied($tenantId) ?? $this->run(function () use ($tenantId, $requestId) {
            $request = $this->repo->getRequest($tenantId, $requestId);
            if ($request === null) {
                throw new ApprovalNotFoundException('Approval request not found');
            }
            return $request;
        }, 'Failed to load approval request');
    }

    /**
     * `$userRoles` must come from the verified token's user; a role in the body is ignored.
     *
     * @param array<int, string> $userRoles
     */
    public function decide(string $tenantId, ?string $userId, array $userRoles, string $requestId, array $input): Response
    {
        return $this->denied($tenantId, $input, $userId) ?? $this->run(
            fn () => $this->repo->decide(
                $tenantId,
                $requestId,
                (string)$userId,
                $userRoles,
                $input['decision'] ?? null,
                isset($input['notes']) && is_string($input['notes']) ? $input['notes'] : null
            ),
            'Failed to record approval decision'
        );
    }
}
