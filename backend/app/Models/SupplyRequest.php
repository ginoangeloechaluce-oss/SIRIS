<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class SupplyRequest extends Model
{
    /**
     * Attributes that may be assigned through mass assignment.
     *
     * The request number and requester identity are assigned
     * explicitly by trusted application logic.
     * Status and release fields are controlled by workflow logic.
     */
    protected $fillable = [
        'purpose',
    ];

    /**
     * Define how database values are represented in PHP.
     */
    protected function casts(): array
    {
        return [
            'released_at' => 'datetime',
        ];
    }

    /**
     * The user who submitted the request.
     */
    public function requester(): BelongsTo
    {
        return $this->belongsTo(User::class, 'requester_id');
    }

    /**
     * The user who processed the release.
     */
    public function releasedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'released_by_id');
    }

    /**
     * The individual supply items included in the request.
     */
    public function items(): HasMany
    {
        return $this->hasMany(SupplyRequestItem::class);
    }

    /**
     * The history of status changes for this request.
     */
    public function statusHistories(): HasMany
    {
        return $this->hasMany(RequestStatusHistory::class);
    }
}
