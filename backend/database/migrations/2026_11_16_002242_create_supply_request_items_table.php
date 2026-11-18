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
        Schema::create('supply_request_items', function (Blueprint $table) {
            $table->id();

            // The request containing this line item.
            $table->foreignId('supply_request_id')
                ->constrained('supply_requests')
                ->restrictOnDelete();

            // The inventory master record for the requested supply.
            $table->foreignId('inventory_item_id')
                ->constrained('inventory_items')
                ->restrictOnDelete();

            // Preserve the information displayed on the RIS.
            $table->string('stock_no_snapshot', 50);
            $table->string('item_description_snapshot', 255);
            $table->string('unit_of_measure_snapshot', 50);

            // Requested and issued quantities.
            $table->decimal('quantity_requested', 12, 2);
            $table->boolean('stock_available')->nullable();
            $table->decimal('quantity_issued', 12, 2)->nullable();

            // Item-specific remarks from the RIS.
            $table->text('remarks')->nullable();

            // Prevent duplicate lines for the same inventory item
            // within a single request.
            $table->unique(
                ['supply_request_id', 'inventory_item_id'],
                'supply_request_items_request_item_unique'
            );

            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('supply_request_items');
    }
};
