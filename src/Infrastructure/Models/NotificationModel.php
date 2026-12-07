<?php

namespace InventoryApp\Infrastructure\Models;

use Illuminate\Database\Eloquent\Model;

class NotificationModel extends Model
{
    protected $table = 'notifications';
    public $incrementing = false;
    protected $keyType = 'string';
    public $timestamps = false;

    protected $fillable = [
        'id',
        'tenant_id',
        'title',
        'message',
        'type',
        'is_read',
        'snoozed_until',
        'escalated_at',
        'escalation_level',
        'created_at',
    ];

    protected $casts = [
        'is_read' => 'boolean',
        'escalation_level' => 'integer',
    ];
}
