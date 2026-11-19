<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class InventoryMovement extends Model
{
    /**
     * Movement records are transaction-sensitive.
     *
     * Keep mass assignment guarded by default. Future application
     * services will explicitly assign the fields and save the record.
     */
    protected $fillable = [];

    /**
     * Define how database values are represented in PHP.
     */
    protected function casts(): array
    {
        return [
            'quantity' => 'decimal:2',
            'unit_cost' => 'decimal:4',
            'total_cost' => 'decimal:2',
            'occurred_at' => 'datetime',
        ];
    }

    /**
     * The inventory item affected by this movement.
     */
    public function inventoryItem(): BelongsTo
    {
        return $this->belongsTo(InventoryItem::class);
    }

    /**
     * The request line associated with this movement, if applicable.
     */
    public function supplyRequestItem(): BelongsTo
    {
        return $this->belongsTo(SupplyRequestItem::class);
    }

    /**
     * The user who performed the movement.
     */
    public function performedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'performed_by_id');
    }
}
