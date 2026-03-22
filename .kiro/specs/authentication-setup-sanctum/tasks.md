# Implementation Tasks: Authentication Setup (Laravel Sanctum)

**Story:** 1.5 - Authentication Setup (Laravel Sanctum)  
**Status:** 40% Complete - Critical gaps identified  
**Priority:** P1 - Blocks all authentication testing

---

## Task 1: Update Users Table Migration

**File:** `database/migrations/0001_01_01_000000_create_users_table.php`

**Status:** ✅ Complete

**Description:** Add `uuid` and `role` columns to users table with appropriate indexes.

**Changes Required:**

```php
<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('users', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();  // ADD THIS LINE
            $table->string('name');
            $table->string('email')->unique();
            $table->timestamp('email_verified_at')->nullable();
            $table->string('password');
            $table->enum('role', ['customer', 'service_advisor'])->default('customer');  // ADD THIS LINE
            $table->rememberToken();
            $table->timestamps();

            // ADD THESE INDEXES
            $table->index('uuid');
            $table->index('role');
        });

        Schema::create('password_reset_tokens', function (Blueprint $table) {
            $table->string('email')->primary();
            $table->string('token');
            $table->timestamp('created_at')->nullable();
        });

        Schema::create('sessions', function (Blueprint $table) {
            $table->string('id')->primary();
            $table->foreignId('user_id')->nullable()->index();
            $table->string('ip_address', 45)->nullable();
            $table->text('user_agent')->nullable();
            $table->longText('payload');
            $table->integer('last_activity')->index();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('users');
        Schema::dropIfExists('password_reset_tokens');
        Schema::dropIfExists('sessions');
    }
};
```

**Acceptance Criteria:**

- [ ] `uuid` column added with CHAR(36) type
- [ ] `uuid` column has UNIQUE constraint
- [ ] `role` column added with ENUM type
- [ ] `role` column defaults to 'customer'
- [ ] Index created on `uuid` column
- [ ] Index created on `role` column
- [ ] Migration runs without errors

**Testing:**

```bash
# Run migration
make migrate-fresh

# Verify columns exist
docker-compose exec app php artisan tinker
>>> Schema::hasColumn('users', 'uuid')
# Expected: true

>>> Schema::hasColumn('users', 'role')
# Expected: true

>>> Schema::getColumnType('users', 'role')
# Expected: "string" (enum is stored as string)

# Verify indexes
>>> DB::select("SHOW INDEXES FROM users WHERE Column_name = 'uuid'")
# Expected: Array with index info

>>> DB::select("SHOW INDEXES FROM users WHERE Column_name = 'role'")
# Expected: Array with index info
```

---

## Task 2: Update User Model

**File:** `app/Models/User.php`

**Status:** ✅ Complete

**Description:** Add HasApiTokens trait, UUID auto-generation, and role helper methods.

**Changes Required:**

```php
<?php

namespace App\Models;

use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Laravel\Sanctum\HasApiTokens;  // ADD THIS IMPORT
use Illuminate\Support\Str;  // ADD THIS IMPORT

#[Fillable(['name', 'email', 'password', 'role'])]  // ADD 'role' TO ARRAY
#[Hidden(['password', 'remember_token'])]
class User extends Authenticatable
{
    /** @use HasFactory<UserFactory> */
    use HasApiTokens, HasFactory, Notifiable;  // ADD HasApiTokens TO USE STATEMENT

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
        ];
    }

    /**
     * Boot method to auto-generate UUID
     *
     * ADD THIS ENTIRE METHOD
     */
    protected static function boot()
    {
        parent::boot();

        static::creating(function ($user) {
            if (empty($user->uuid)) {
                $user->uuid = (string) Str::uuid();
            }
        });
    }

    /**
     * Check if user has a specific role
     *
     * ADD THIS METHOD
     *
     * @param string $role
     * @return bool
     */
    public function hasRole(string $role): bool
    {
        return $this->role === $role;
    }

    /**
     * Check if user is a customer
     *
     * ADD THIS METHOD
     *
     * @return bool
     */
    public function isCustomer(): bool
    {
        return $this->role === 'customer';
    }

    /**
     * Check if user is a service advisor
     *
     * ADD THIS METHOD
     *
     * @return bool
     */
    public function isServiceAdvisor(): bool
    {
        return $this->role === 'service_advisor';
    }
}
```

**Acceptance Criteria:**

- [ ] HasApiTokens trait imported and used
- [ ] 'role' added to fillable array
- [ ] boot() method implemented for UUID generation
- [ ] hasRole() method implemented
- [ ] isCustomer() method implemented
- [ ] isServiceAdvisor() method implemented
- [ ] No syntax errors

**Testing:**

```bash
# Test UUID auto-generation
docker-compose exec app php artisan tinker
>>> $user = App\Models\User::create([
...   'name' => 'Test User',
...   'email' => 'test@example.com',
...   'password' => bcrypt('password'),
... ]);
>>> $user->uuid
# Expected: UUID string (e.g., "550e8400-e29b-41d4-a716-446655440000")

# Test role default
>>> $user->role
# Expected: "customer"

# Test token creation
>>> $token = $user->createToken('test-token');
>>> $token->plainTextToken
# Expected: 64-character token string

# Test role helper methods
>>> $user->isCustomer()
# Expected: true

>>> $user->isServiceAdvisor()
# Expected: false

>>> $user->hasRole('customer')
# Expected: true

# Test service advisor
>>> $advisor = App\Models\User::create([
...   'name' => 'Advisor',
...   'email' => 'advisor@example.com',
...   'password' => bcrypt('password'),
...   'role' => 'service_advisor',
... ]);
>>> $advisor->isServiceAdvisor()
# Expected: true
```

---

## Task 3: Update User Factory

**File:** `database/factories/UserFactory.php`

**Status:** ✅ Complete

**Description:** Update factory to support role attribute for testing.

**Changes Required:**

```php
<?php

namespace Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

/**
 * @extends \Illuminate\Database\Eloquent\Factories\Factory<\App\Models\User>
 */
class UserFactory extends Factory
{
    /**
     * The current password being used by the factory.
     */
    protected static ?string $password;

    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'name' => fake()->name(),
            'email' => fake()->unique()->safeEmail(),
            'email_verified_at' => now(),
            'password' => static::$password ??= Hash::make('password'),
            'remember_token' => Str::random(10),
            'role' => 'customer',  // ADD THIS LINE
        ];
    }

    /**
     * Indicate that the model's email address should be unverified.
     */
    public function unverified(): static
    {
        return $this->state(fn (array $attributes) => [
            'email_verified_at' => null,
        ]);
    }

    /**
     * Indicate that the user is a service advisor.
     *
     * ADD THIS METHOD
     */
    public function serviceAdvisor(): static
    {
        return $this->state(fn (array $attributes) => [
            'role' => 'service_advisor',
        ]);
    }

    /**
     * Indicate that the user is a customer.
     *
     * ADD THIS METHOD
     */
    public function customer(): static
    {
        return $this->state(fn (array $attributes) => [
            'role' => 'customer',
        ]);
    }
}
```

**Acceptance Criteria:**

- [ ] Default role is 'customer'
- [ ] serviceAdvisor() state method added
- [ ] customer() state method added
- [ ] Factory works with new User model

**Testing:**

```bash
# Test factory
docker-compose exec app php artisan tinker
>>> $customer = App\Models\User::factory()->create();
>>> $customer->role
# Expected: "customer"

>>> $advisor = App\Models\User::factory()->serviceAdvisor()->create();
>>> $advisor->role
# Expected: "service_advisor"

>>> $explicitCustomer = App\Models\User::factory()->customer()->create();
>>> $explicitCustomer->role
# Expected: "customer"
```

---

## Task 4: Create Feature Tests for Authentication

**File:** `tests/Feature/Auth/SanctumAuthenticationTest.php`

**Status:** ✅ Complete

**Description:** Create comprehensive feature tests for Sanctum authentication.

**Changes Required:**

```php
<?php

namespace Tests\Feature\Auth;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SanctumAuthenticationTest extends TestCase
{
    use RefreshDatabase;

    public function test_unauthenticated_request_returns_401(): void
    {
        $response = $this->getJson('/api/v1/appointments');

        $response->assertStatus(401);
        $response->assertJsonStructure([
            'type',
            'title',
            'status',
            'detail',
        ]);
        $response->assertJson([
            'type' => 'https://api.unified-scheduler.com/errors/unauthorized',
            'status' => 401,
        ]);
    }

    public function test_authenticated_request_with_valid_token_succeeds(): void
    {
        $user = User::factory()->create(['role' => 'customer']);
        $token = $user->createToken('test-token')->plainTextToken;

        $response = $this->withToken($token)
            ->getJson('/api/v1/appointments');

        $response->assertStatus(200);
    }

    public function test_invalid_token_returns_401(): void
    {
        $response = $this->withToken('invalid-token-here')
            ->getJson('/api/v1/appointments');

        $response->assertStatus(401);
    }

    public function test_customer_cannot_access_service_advisor_route(): void
    {
        $customer = User::factory()->create(['role' => 'customer']);
        $token = $customer->createToken('test')->plainTextToken;

        // Assuming there's a service advisor only route
        $response = $this->withToken($token)
            ->getJson('/api/v1/admin/appointments');

        $response->assertStatus(403);
        $response->assertJson([
            'type' => 'https://api.unified-scheduler.com/errors/forbidden',
            'status' => 403,
        ]);
    }

    public function test_service_advisor_can_access_service_advisor_route(): void
    {
        $advisor = User::factory()->serviceAdvisor()->create();
        $token = $advisor->createToken('test')->plainTextToken;

        // Assuming there's a service advisor only route
        $response = $this->withToken($token)
            ->getJson('/api/v1/admin/appointments');

        $response->assertStatus(200);
    }

    public function test_user_role_defaults_to_customer(): void
    {
        $user = User::factory()->create();

        $this->assertEquals('customer', $user->role);
    }

    public function test_user_uuid_is_auto_generated(): void
    {
        $user = User::factory()->create();

        $this->assertNotNull($user->uuid);
        $this->assertMatchesRegularExpression(
            '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i',
            $user->uuid
        );
    }

    public function test_token_creation_works(): void
    {
        $user = User::factory()->create();
        $token = $user->createToken('test-token');

        $this->assertNotNull($token->plainTextToken);
        $this->assertEquals(64, strlen(explode('|', $token->plainTextToken)[1]));
    }

    public function test_role_helper_methods_work(): void
    {
        $customer = User::factory()->customer()->create();
        $advisor = User::factory()->serviceAdvisor()->create();

        $this->assertTrue($customer->isCustomer());
        $this->assertFalse($customer->isServiceAdvisor());
        $this->assertTrue($customer->hasRole('customer'));

        $this->assertTrue($advisor->isServiceAdvisor());
        $this->assertFalse($advisor->isCustomer());
        $this->assertTrue($advisor->hasRole('service_advisor'));
    }
}
```

**Acceptance Criteria:**

- [ ] All tests pass
- [ ] Tests cover authentication scenarios
- [ ] Tests cover role-based authorization
- [ ] Tests cover UUID generation
- [ ] Tests cover token creation

**Testing:**

```bash
# Run tests
make test

# Or run specific test file
docker-compose exec app php artisan test --filter=SanctumAuthenticationTest
```

---

## Task 5: Update Database Seeder

**File:** `database/seeders/DatabaseSeeder.php`

**Status:** ✅ Complete

**Description:** Create test users with tokens for manual testing.

**Changes Required:**

```php
<?php

namespace Database\Seeders;

use App\Models\User;
use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    /**
     * Seed the application's database.
     */
    public function run(): void
    {
        // Create test customer
        $customer = User::factory()->create([
            'name' => 'Test Customer',
            'email' => 'customer@example.com',
            'role' => 'customer',
        ]);

        $customerToken = $customer->createToken('mobile-app');
        $this->command->info('Customer Token: ' . $customerToken->plainTextToken);

        // Create test service advisor
        $advisor = User::factory()->create([
            'name' => 'Test Advisor',
            'email' => 'advisor@example.com',
            'role' => 'service_advisor',
        ]);

        $advisorToken = $advisor->createToken('web-dashboard');
        $this->command->info('Advisor Token: ' . $advisorToken->plainTextToken);
    }
}
```

**Acceptance Criteria:**

- [ ] Seeder creates customer user
- [ ] Seeder creates service advisor user
- [ ] Tokens are displayed in console output
- [ ] Seeder runs without errors

**Testing:**

```bash
# Run seeder
make migrate-fresh

# Tokens will be displayed in output
# Save these tokens for manual API testing
```

---

## Verification Checklist

After completing all tasks, verify the following:

- [ ] Users table has `uuid` column with unique constraint
- [ ] Users table has `role` column with default 'customer'
- [ ] User model has HasApiTokens trait
- [ ] User model auto-generates UUID on creation
- [ ] User model has role helper methods
- [ ] Token creation works via Tinker
- [ ] Authentication works with Bearer token
- [ ] Role middleware works correctly
- [ ] All feature tests pass
- [ ] Seeder creates test users with tokens

**Final Test:**

```bash
# Get token from seeder output
TOKEN="your-token-here"

# Test authenticated request
curl -X GET http://localhost:8000/api/v1/appointments \
  -H "Authorization: Bearer $TOKEN" \
  -H "Accept: application/json"

# Expected: 200 OK (or empty array if no appointments)
```

---

## Dependencies

**Blocks:**

- All EPIC 3, 4, 5, 6, 7 stories (require authentication)
- Story 1.2 rate limiting tests (require tokens)
- Story 1.4 RFC 7807 tests (require 401/403 scenarios)

**Depends On:**

- Story 1.1 (Docker) - ✅ Complete
- Story 1.2 (Middleware) - ⚠️ Partial (RoleMiddleware exists)

---

## Estimated Effort

- Task 1: 15 minutes
- Task 2: 20 minutes
- Task 3: 10 minutes
- Task 4: 30 minutes
- Task 5: 10 minutes

**Total: ~1.5 hours**
