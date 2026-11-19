<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class InventoryItem extends Model
{
    /**
     * Attributes that may be assigned through mass assignment.
     *
     * Stock quantity and average cost are intentionally excluded.
     * They must be updated through controlled inventory operations.
     */
    protected $fillable = [
        'stock_no',
        'name',
        'description',
        'unit_of_measure',
        'reorder_level',
        'is_active',
    ];

    /**
     * Define how database values are represented in PHP.
     */
    protected function casts(): array
    {
        return [
            'quantity_on_hand' => 'decimal:2',
            'average_unit_cost' => 'decimal:4',
            'reorder_level' => 'decimal:2',
            'is_active' => 'boolean',
        ];
    }

    /**
     * An inventory item can appear in many request lines.
     */
    public function requestItems(): HasMany
    {
        return $this->hasMany(SupplyRequestItem::class);
    }

    /**
     * An inventory item can have many stock movements.
     */
    public function movements(): HasMany
    {
        return $this->hasMany(InventoryMovement::class);
    }
}
