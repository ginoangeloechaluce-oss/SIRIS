<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class RequestStatusHistory extends Model
{
    /**
     * Status history is controlled by application workflow logic.
     */
    protected $fillable = [];

    /**
     * This table uses changed_at instead of Laravel's
     * conventional created_at and updated_at columns.
     */
    public $timestamps = false;

    /**
     * Define how database values are represented in PHP.
     */
    protected function casts(): array
    {
        return [
            'changed_at' => 'datetime',
        ];
    }

    /**
     * The request whose status changed.
     */
    public function supplyRequest(): BelongsTo
    {
        return $this->belongsTo(SupplyRequest::class);
    }

    /**
     * The user who made the status change.
     */
    public function changedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'changed_by_id');
    }
}
