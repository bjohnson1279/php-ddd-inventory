<?php

declare(strict_types=1);

namespace InventoryApp\Infrastructure\Models;

use Illuminate\Database\Eloquent\Model;

class CrdtReplicaStateModel extends Model
{
    protected $table = 'crdt_replica_states';
    public $incrementing = false;
    protected $keyType = 'string';
    public $timestamps = false;

    protected $fillable = [
        'id',
        'tenant_id',
        'sku',
        'location_id',
        'increments',
        'decrements',
        'version',
        'updated_at',
    ];

    protected $casts = [
        'increments' => 'array',
        'decrements' => 'array',
        'version' => 'integer',
    ];
}
