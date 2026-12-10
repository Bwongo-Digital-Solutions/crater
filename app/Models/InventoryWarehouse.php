<?php

namespace Crater\Models;

use Illuminate\Database\Eloquent\Model;

class InventoryWarehouse extends Model
{
    protected $table = 'inventory_warehouses';

    protected $guarded = ['id'];

    protected $casts = [
        'is_default' => 'boolean',
        'is_active' => 'boolean',
    ];

    public function batches()
    {
        return $this->hasMany(InventoryBatch::class, 'warehouse_id');
    }

    public function movements()
    {
        return $this->hasMany(InventoryMovement::class, 'warehouse_id');
    }
}
