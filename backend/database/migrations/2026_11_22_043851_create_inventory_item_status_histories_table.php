<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Create the inventory item status history table.
     */
    public function up(): void
    {
        Schema::create(
            'inventory_item_status_histories',
            function (Blueprint $table): void {
                $table->id();

                // Inventory record affected by the status change.
                $table->foreignId('inventory_item_id')
                    ->constrained('inventory_items')
                    ->restrictOnDelete();

                // User responsible for the change.
                $table->foreignId('changed_by_id')
                    ->constrained('users')
                    ->restrictOnDelete();

                // Record the previous and new states.
                $table->string('from_status', 30);
                $table->string('to_status', 30);

                // Explanation or reference, when provided.
                $table->text('remarks')->nullable();

                // Time at which the status change occurred.
                $table->timestamp('changed_at')->useCurrent();

                // Supports history queries for a specific inventory item.
                $table->index(
                    ['inventory_item_id', 'changed_at'],
                    'inventory_item_status_histories_item_changed_idx'
                );
            }
        );
    }

    /**
     * Remove the table if this migration is rolled back.
     */
    public function down(): void
    {
        Schema::dropIfExists('inventory_item_status_histories');
    }
};
