<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        if (DB::getDriverName() === 'sqlite') {
            // SQLite enforces CHECK constraints — recreate with updated constraint
            DB::statement('CREATE TABLE users_new AS SELECT * FROM users');
            DB::statement('DROP TABLE users');
            DB::statement("
                CREATE TABLE users (
                    id INTEGER PRIMARY KEY AUTOINCREMENT,
                    uuid TEXT NOT NULL UNIQUE,
                    name TEXT NOT NULL,
                    email TEXT NOT NULL UNIQUE,
                    email_verified_at TEXT,
                    password TEXT NOT NULL,
                    role TEXT NOT NULL DEFAULT 'customer' CHECK(role IN ('customer', 'service_advisor', 'technician')),
                    remember_token TEXT,
                    created_at TEXT,
                    updated_at TEXT
                )
            ");
            DB::statement('INSERT INTO users SELECT * FROM users_new');
            DB::statement('DROP TABLE users_new');

            return;
        }

        DB::statement("ALTER TABLE users MODIFY COLUMN role ENUM('customer', 'service_advisor', 'technician') NOT NULL DEFAULT 'customer'");
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'sqlite') {
            return;
        }

        DB::statement("ALTER TABLE users MODIFY COLUMN role ENUM('customer', 'service_advisor') NOT NULL DEFAULT 'customer'");
    }
};
