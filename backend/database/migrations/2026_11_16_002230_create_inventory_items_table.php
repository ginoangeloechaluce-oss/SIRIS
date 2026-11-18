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
        Schema::create('inventory_items', function (Blueprint $table) {
            $table->id();

            // Stock number assigned by the Inventory Custodian.
            $table->string('stock_no', 50)->unique();

            // Supply master information.
            $table->string('name', 150);
            $table->text('description')->nullable();
            $table->string('unit_of_measure', 50);

            // Current inventory balance and costing.
            $table->decimal('quantity_on_hand', 12, 2)->default(0);
            $table->decimal('average_unit_cost', 12, 4)->default(0);

            // Low-stock monitoring and item status.
            $table->decimal('reorder_level', 12, 2)->default(0);
            $table->boolean('is_active')->default(true);

            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('inventory_items');
    }
};
