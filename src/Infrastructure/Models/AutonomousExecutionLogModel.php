<?php

declare(strict_types=1);

namespace InventoryApp\Infrastructure\Models;

use Illuminate\Database\Eloquent\Model;

class AutonomousExecutionLogModel extends Model
{
    protected $table = 'autonomous_execution_logs';
    public $incrementing = false;
    protected $keyType = 'string';
    public $timestamps = false;

    protected $fillable = [
        'id',
        'tenant_id',
        'sku',
        'action',
        'quantity',
        'mode',
        'status',
        'trigger_source',
        'created_at',
        'decided_at',
    ];

    protected $casts = [
        'quantity' => 'integer',
    ];
}
