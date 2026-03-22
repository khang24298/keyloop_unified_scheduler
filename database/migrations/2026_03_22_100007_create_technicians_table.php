<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('technicians', function (Blueprint $table) {
            $table->id();
            $table->char('uuid', 36)->unique();
            $table->foreignId('dealership_id')
                ->constrained('dealerships')
                ->onDelete('cascade');
            $table->string('first_name', 100);
            $table->string('last_name', 100);
            $table->string('email', 255)->nullable()->unique();
            $table->enum('status', ['active', 'on_leave', 'inactive'])
                ->default('active');
            $table->timestamps();

            // Indexes
            $table->index(['dealership_id', 'status'], 'idx_tech_dealership_status');
            $table->index('email', 'idx_tech_email');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('technicians');
    }
};
