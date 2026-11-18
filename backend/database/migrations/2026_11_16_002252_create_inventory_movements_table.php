<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('inventory_movements', function (Blueprint $table) {
            $table->id();

            // The inventory item whose quantity changes.
            $table->foreignId('inventory_item_id')
                ->constrained('inventory_items')
                ->restrictOnDelete();

            // Populated for movements associated with a request line.
            $table->foreignId('supply_request_item_id')
                ->nullable()
                ->constrained('supply_request_items')
                ->restrictOnDelete();

            // User who performed the movement.
            $table->foreignId('performed_by_id')
                ->constrained('users')
                ->restrictOnDelete();

            // Term-project movement types: restock, release, disposal.
            $table->string('movement_type', 30);

            // Store the quantity as a positive value.
            $table->decimal('quantity', 12, 2);

            // Cost snapshot at the time of the movement.
            $table->decimal('unit_cost', 12, 4);
            $table->decimal('total_cost', 14, 2);

            // When the stock movement actually occurred.
            $table->timestamp('occurred_at')->useCurrent();

            // Optional explanation or reference.
            $table->text('remarks')->nullable();

            // Supports filtering movements by type and date.
            $table->index(
                ['movement_type', 'occurred_at'],
                'inventory_movements_type_occurred_idx'
            );

            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('inventory_movements');
    }
};
