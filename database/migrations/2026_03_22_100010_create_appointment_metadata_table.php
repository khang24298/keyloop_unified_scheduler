<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('appointment_metadata', function (Blueprint $table) {
            $table->id();
            $table->foreignId('appointment_id')
                ->constrained('appointments')
                ->onDelete('cascade');
            $table->string('key', 100);
            $table->text('value')->nullable();

            // Composite unique constraint
            $table->unique(['appointment_id', 'key'], 'idx_appointment_key');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('appointment_metadata');
    }
};
