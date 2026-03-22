<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('technician_specializations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('technician_id')
                ->constrained('technicians')
                ->onDelete('cascade');
            $table->foreignId('service_type_id')
                ->constrained('service_types')
                ->onDelete('cascade');

            // Composite unique constraint
            $table->unique(['technician_id', 'service_type_id'], 'idx_tech_service');
            $table->index('service_type_id', 'idx_service_type');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('technician_specializations');
    }
};
