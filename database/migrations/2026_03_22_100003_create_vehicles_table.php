<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('vehicles', function (Blueprint $table) {
            $table->id();
            $table->char('uuid', 36)->unique();
            $table->foreignId('customer_id')
                ->constrained('customers')
                ->onDelete('cascade');
            $table->string('vin', 17)->unique();
            $table->string('make', 100);
            $table->string('model', 100);
            $table->smallInteger('year')->unsigned();
            $table->string('license_plate', 20)->nullable();
            $table->timestamps();
            $table->softDeletes();

            // Indexes
            $table->index('vin', 'idx_vin');
            $table->index('customer_id', 'idx_customer_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('vehicles');
    }
};
