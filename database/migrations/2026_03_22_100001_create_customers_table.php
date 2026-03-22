<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('customers', function (Blueprint $table) {
            $table->id();
            $table->char('uuid', 36)->unique();
            $table->string('first_name', 100);
            $table->string('last_name', 100);
            $table->string('email', 255)->unique();
            $table->string('phone', 30);
            $table->timestamps();
            $table->softDeletes();

            // Indexes
            $table->index('email', 'idx_customer_email');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('customers');
    }
};
