<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('service_bays', function (Blueprint $table) {
            $table->id();
            $table->char('uuid', 36)->unique();
            $table->foreignId('dealership_id')
                ->constrained('dealerships')
                ->onDelete('cascade');
            $table->string('name', 100);
            $table->string('bay_type', 50)->nullable();
            $table->enum('status', ['active', 'maintenance', 'inactive'])
                ->default('active');
            $table->timestamps();

            // Indexes
            $table->index(['dealership_id', 'status'], 'idx_bay_dealership_status');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('service_bays');
    }
};
