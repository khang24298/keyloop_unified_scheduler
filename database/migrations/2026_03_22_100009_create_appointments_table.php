<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('appointments', function (Blueprint $table) {
            $table->id();
            $table->char('uuid', 36)->unique();

            // Foreign keys with RESTRICT
            $table->foreignId('customer_id')
                ->constrained('customers')
                ->onDelete('restrict');
            $table->foreignId('vehicle_id')
                ->constrained('vehicles')
                ->onDelete('restrict');
            $table->foreignId('dealership_id')
                ->constrained('dealerships')
                ->onDelete('restrict');
            $table->foreignId('service_type_id')
                ->constrained('service_types')
                ->onDelete('restrict');
            $table->foreignId('technician_id')
                ->constrained('technicians')
                ->onDelete('restrict');
            $table->foreignId('service_bay_id')
                ->constrained('service_bays')
                ->onDelete('restrict');

            // Scheduling fields
            $table->dateTime('scheduled_start_at');
            $table->dateTime('scheduled_end_at');

            // Status enum
            $table->enum('status', ['pending', 'confirmed', 'in_progress', 'completed', 'cancelled'])
                ->default('confirmed');

            // Optional notes
            $table->text('notes')->nullable();

            $table->timestamps();
            $table->softDeletes();

            // Performance indexes
            $table->index(['service_bay_id', 'scheduled_start_at', 'scheduled_end_at'], 'idx_bay_window');
            $table->index(['technician_id', 'scheduled_start_at', 'scheduled_end_at'], 'idx_tech_window');
            $table->index(['dealership_id', 'scheduled_start_at', 'status'], 'idx_dealer_date');
            $table->index(['customer_id', 'status'], 'idx_customer_appt');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('appointments');
    }
};
