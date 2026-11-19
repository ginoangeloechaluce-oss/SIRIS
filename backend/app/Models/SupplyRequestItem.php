<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class SupplyRequestItem extends Model
{
    /**
     * Attributes that may be assigned through mass assignment.
     *
     * Request identity and item snapshots are assigned by
     * trusted application logic.
     * Availability and issued quantity are workflow-controlled.
     */
    protected $fillable = [
        'inventory_item_id',
        'quantity_requested',
        'remarks',
    ];

    /**
     * Define how database values are represented in PHP.
     */
    protected function casts(): array
    {
        return [
            'quantity_requested' => 'decimal:2',
            'stock_available' => 'boolean',
            'quantity_issued' => 'decimal:2',
        ];
    }

    /**
     * The request containing this item.
     */
    public function supplyRequest(): BelongsTo
    {
        return $this->belongsTo(SupplyRequest::class);
    }

    /**
     * The inventory record for this item.
     */
    public function inventoryItem(): BelongsTo
    {
        return $this->belongsTo(InventoryItem::class);
    }

    /**
     * Stock movements associated with this request item.
     */
    public function movements(): HasMany
    {
        return $this->hasMany(InventoryMovement::class);
    }
}
