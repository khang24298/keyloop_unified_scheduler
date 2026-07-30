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
            
            // Removed unique() from email and made it nullable
            $table->string('email', 255)->nullable(); 
            
            // Made phone unique as it acts as the primary identifier
            $table->string('phone', 30)->unique(); 
            
            $table->timestamps();
            $table->softDeletes();

            // Indexes
            $table->index('email', 'idx_customer_email');
            $table->index('phone', 'idx_customer_phone');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('customers');
    }
};
