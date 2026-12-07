<?php

namespace InventoryApp\Application\Notification\Services;

use InventoryApp\Infrastructure\Models\NotificationModel;
use Ramsey\Uuid\Uuid;

class NotificationService
{
    public function createNotification(string $tenantId, string $title, string $message, string $type = 'info'): void
    {
        NotificationModel::create([
            'id' => Uuid::uuid4()->toString(),
            'tenant_id' => $tenantId,
            'title' => $title,
            'message' => $message,
            'type' => $type,
            'is_read' => false,
            'created_at' => date('Y-m-d H:i:s'),
        ]);
    }

    public function getNotifications(string $tenantId): array
    {
        return NotificationModel::where('tenant_id', $tenantId)
            ->orderBy('created_at', 'desc')
            ->get()
            ->toArray();
    }

    public function markAsRead(string $tenantId, string $notificationId): void
    {
        NotificationModel::where('tenant_id', $tenantId)
            ->where('id', $notificationId)
            ->update(['is_read' => true]);
    }

    public function markAllAsRead(string $tenantId): void
    {
        NotificationModel::where('tenant_id', $tenantId)
            ->update(['is_read' => true]);
    }

    public function snooze(string $tenantId, string $notificationId, ?string $snoozedUntil = null, int $durationMinutes = 60): array
    {
        if ($durationMinutes <= 0) {
            throw new \InvalidArgumentException('durationMinutes must be positive');
        }

        $notification = NotificationModel::where('tenant_id', $tenantId)
            ->where('id', $notificationId)
            ->first();

        if ($notification === null) {
            throw new \InvalidArgumentException('Notification not found');
        }

        $until = $snoozedUntil !== null && trim($snoozedUntil) !== ''
            ? trim($snoozedUntil)
            : date('Y-m-d H:i:s', time() + ($durationMinutes * 60));

        $notification->snoozed_until = $until;
        $notification->save();

        return $notification->toArray();
    }

    public function escalate(string $tenantId, string $notificationId, ?string $reason = null): array
    {
        $notification = NotificationModel::where('tenant_id', $tenantId)
            ->where('id', $notificationId)
            ->first();

        if ($notification === null) {
            throw new \InvalidArgumentException('Notification not found');
        }

        $notification->escalation_level = ((int) ($notification->escalation_level ?? 0)) + 1;
        $notification->escalated_at = date('Y-m-d H:i:s');
        $notification->type = 'error';
        if ($reason !== null && trim($reason) !== '') {
            $notification->message = $notification->message . ' [Escalated: ' . trim($reason) . ']';
        }
        $notification->save();

        return $notification->toArray();
    }
}
