<?php

namespace InventoryApp\Infrastructure\Http\Controllers;

use InventoryApp\Infrastructure\Http\Response;
use InventoryApp\Infrastructure\Http\RequestInterface;
use InventoryApp\Application\Notification\Services\NotificationService;
use Exception;

class NotificationController
{
    private NotificationService $service;

    public function __construct()
    {
        $this->service = new NotificationService();
    }

    public function list(RequestInterface $request, string $tenantId)
    {
        try {
            $notifications = $this->service->getNotifications($tenantId);
            return new Response(['notifications' => $notifications], 200);
        } catch (Exception $e) {
            if (!($e instanceof \InvalidArgumentException || $e instanceof \ValidationException || $e instanceof \DomainException)) {
                error_log('[NotificationController.php] ' . $e->getMessage());
                return new Response(['error' => 'An internal server error occurred.'], 500);
            }
            return new Response(['error' => $e->getMessage()], 400);
        }
    }

    public function read(RequestInterface $request, string $tenantId, string $id)
    {
        try {
            $this->service->markAsRead($tenantId, $id);
            return new Response(['message' => 'Notification marked as read'], 200);
        } catch (Exception $e) {
            if (!($e instanceof \InvalidArgumentException || $e instanceof \ValidationException || $e instanceof \DomainException)) {
                error_log('[NotificationController.php] ' . $e->getMessage());
                return new Response(['error' => 'An internal server error occurred.'], 500);
            }
            return new Response(['error' => $e->getMessage()], 400);
        }
    }

    public function readAll(RequestInterface $request, string $tenantId)
    {
        try {
            $this->service->markAllAsRead($tenantId);
            return new Response(['message' => 'All notifications marked as read'], 200);
        } catch (Exception $e) {
            if (!($e instanceof \InvalidArgumentException || $e instanceof \ValidationException || $e instanceof \DomainException)) {
                error_log('[NotificationController.php] ' . $e->getMessage());
                return new Response(['error' => 'An internal server error occurred.'], 500);
            }
            return new Response(['error' => $e->getMessage()], 400);
        }
    }

    public function snooze(RequestInterface $request, string $tenantId, string $id)
    {
        try {
            $data = $request->validate([
                'snoozedUntil' => 'nullable|string',
                'snoozed_until' => 'nullable|string',
                'durationMinutes' => 'nullable|integer',
                'duration_minutes' => 'nullable|integer',
            ]);
            $snoozedUntil = isset($data['snoozedUntil']) ? (string) $data['snoozedUntil'] : (isset($data['snoozed_until']) ? (string) $data['snoozed_until'] : null);
            $durationMinutes = isset($data['durationMinutes']) ? (int) $data['durationMinutes'] : (isset($data['duration_minutes']) ? (int) $data['duration_minutes'] : 60);
            $updated = $this->service->snooze($tenantId, $id, $snoozedUntil, $durationMinutes);
            return new Response(['message' => 'Notification snoozed', 'notification' => $updated], 200);
        } catch (Exception $e) {
            if ($e instanceof \InvalidArgumentException) {
                $status = str_contains($e->getMessage(), 'not found') ? 404 : 400;
                return new Response(['error' => $e->getMessage()], $status);
            }
            if (!($e instanceof \ValidationException || $e instanceof \DomainException)) {
                error_log('[NotificationController.php] ' . $e->getMessage());
                return new Response(['error' => 'An internal server error occurred.'], 500);
            }
            return new Response(['error' => $e->getMessage()], 400);
        }
    }

    public function escalate(RequestInterface $request, string $tenantId, string $id)
    {
        try {
            $data = $request->validate([
                'reason' => 'nullable|string',
            ]);
            $reason = isset($data['reason']) ? (string) $data['reason'] : null;
            $updated = $this->service->escalate($tenantId, $id, $reason);
            return new Response(['message' => 'Notification escalated', 'notification' => $updated], 200);
        } catch (Exception $e) {
            if ($e instanceof \InvalidArgumentException) {
                $status = str_contains($e->getMessage(), 'not found') ? 404 : 400;
                return new Response(['error' => $e->getMessage()], $status);
            }
            if (!($e instanceof \ValidationException || $e instanceof \DomainException)) {
                error_log('[NotificationController.php] ' . $e->getMessage());
                return new Response(['error' => 'An internal server error occurred.'], 500);
            }
            return new Response(['error' => $e->getMessage()], 400);
        }
    }
}
