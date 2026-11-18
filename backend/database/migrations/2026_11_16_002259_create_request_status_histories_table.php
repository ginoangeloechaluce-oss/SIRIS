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
        Schema::create('request_status_histories', function (Blueprint $table) {
            $table->id();

            // The request whose status changed.
            $table->foreignId('supply_request_id')
                ->constrained('supply_requests')
                ->restrictOnDelete();

            // The status before and after the transition.
            // The previous status is null for the initial event.
            $table->string('from_status', 30)->nullable();
            $table->string('to_status', 30);

            // User responsible for the transition.
            $table->foreignId('changed_by_id')
                ->constrained('users')
                ->restrictOnDelete();

            // Optional explanation or comment.
            $table->text('remarks')->nullable();

            // Time of the status transition.
            $table->timestamp('changed_at')->useCurrent();

            // Supports retrieving a request's history by time.
            $table->index(
                ['supply_request_id', 'changed_at'],
                'request_status_histories_request_changed_idx'
            );
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('request_status_histories');
    }
};
