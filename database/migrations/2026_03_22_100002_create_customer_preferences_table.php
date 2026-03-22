<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('customer_preferences', function (Blueprint $table) {
            $table->id();
            $table->foreignId('customer_id')
                ->constrained('customers')
                ->onDelete('cascade');
            $table->string('key', 100);
            $table->text('value')->nullable();

            // Composite unique constraint
            $table->unique(['customer_id', 'key'], 'idx_customer_key');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('customer_preferences');
    }
};
