<?php

namespace App\Models;

// use Illuminate\Contracts\Auth\MustVerifyEmail;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;

#[Fillable(['name', 'email', 'password'])]
#[Hidden(['password', 'remember_token'])]
class User extends Authenticatable
{
    /** @use HasFactory<UserFactory> */
    use HasFactory, Notifiable;

    /**
     * Get the user's submitted supply requests.
     */
    public function supplyRequests(): HasMany
    {
        return $this->hasMany(SupplyRequest::class, 'requester_id');
    }

    /**
     * Get the supply requests released by this user.
     */
    public function releasedRequests(): HasMany
    {
        return $this->hasMany(SupplyRequest::class, 'released_by_id');
    }

    /**
     * Get the inventory movements performed by this user.
     */
    public function inventoryMovements(): HasMany
    {
        return $this->hasMany(InventoryMovement::class, 'performed_by_id');
    }

    /**
     * Get the request-status changes made by this user.
     */
    public function requestStatusChanges(): HasMany
    {
        return $this->hasMany(RequestStatusHistory::class, 'changed_by_id');
    }

    /**
     * Get the attributes that should be cast.
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
	    'is_active' => 'boolean',
        ];
    }
}
