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
        Schema::create('supply_requests', function (Blueprint $table) {
            $table->id();

            // Temporary SIRIS request reference.
            $table->string('request_number', 40)->unique();

            // User who submitted the request.
            $table->foreignId('requester_id')
                ->constrained('users')
                ->restrictOnDelete();

            // Reason for requesting the supplies.
            $table->text('purpose');

            // Current request status.
            $table->string('status', 30)->default('pending');

            // Custodian who processed the release.
            $table->foreignId('released_by_id')
                ->nullable()
                ->constrained('users')
                ->restrictOnDelete();

            $table->timestamp('released_at')->nullable();

            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('supply_requests');
    }
};
