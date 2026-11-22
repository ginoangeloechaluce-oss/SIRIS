<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class InventoryItemStatusHistory extends Model
{
    /**
     * This table records status changes, not stock movements.
     *
     * Values are assigned explicitly because these records are
     * audit-sensitive.
     */
    protected $table = 'inventory_item_status_histories';

    protected $fillable = [];

    /**
     * This table uses changed_at instead of standard timestamps.
     */
    public $timestamps = false;

    /**
     * Cast database values to appropriate PHP types.
     */
    protected function casts(): array
    {
        return [
            'changed_at' => 'datetime',
        ];
    }

    /**
     * The inventory item whose status changed.
     */
    public function inventoryItem(): BelongsTo
    {
        return $this->belongsTo(InventoryItem::class);
    }

    /**
     * The user who performed the status change.
     */
    public function changedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'changed_by_id');
    }
}
