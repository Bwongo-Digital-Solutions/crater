<?php

namespace Crater\Models;

use Illuminate\Database\Eloquent\Model;

class InventoryBatch extends Model
{
    protected $table = 'inventory_batches';

    protected $guarded = ['id'];

    protected $casts = [
        'received_at' => 'date:Y-m-d',
        'expiry_date' => 'date:Y-m-d',
        'quantity_received' => 'decimal:3',
        'quantity_on_hand' => 'decimal:3',
        'unit_cost' => 'integer',
    ];

    public function item()
    {
        return $this->belongsTo(Item::class);
    }

    public function warehouse()
    {
        return $this->belongsTo(InventoryWarehouse::class, 'warehouse_id');
    }

    public function movements()
    {
        return $this->hasMany(InventoryMovement::class, 'batch_id');
    }
}
