<?php

namespace Tests\Unit\Traits;

use App\Traits\HasUuid;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class HasUuidTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        // Create a test table for our test model
        Schema::create('test_uuid_models', function ($table) {
            $table->id();
            $table->char('uuid', 36)->unique();
            $table->string('name');
            $table->timestamps();
        });
    }

    protected function tearDown(): void
    {
        Schema::dropIfExists('test_uuid_models');
        parent::tearDown();
    }

    public function test_has_uuid_trait_generates_valid_uuid_format(): void
    {
        $model = TestUuidModel::create(['name' => 'Test']);

        $this->assertNotNull($model->uuid);
        $this->assertMatchesRegularExpression(
            '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i',
            $model->uuid
        );
    }

    public function test_has_uuid_trait_does_not_overwrite_existing_uuid(): void
    {
        $customUuid = '12345678-1234-1234-1234-123456789012';

        $model = TestUuidModel::create([
            'uuid' => $customUuid,
            'name' => 'Test',
        ]);

        $this->assertEquals($customUuid, $model->uuid);
    }

    public function test_has_uuid_trait_generates_unique_uuids(): void
    {
        $model1 = TestUuidModel::create(['name' => 'Test 1']);
        $model2 = TestUuidModel::create(['name' => 'Test 2']);

        $this->assertNotEquals($model1->uuid, $model2->uuid);
    }
}

/**
 * Test model for HasUuid trait testing
 */
class TestUuidModel extends Model
{
    use HasUuid;

    protected $table = 'test_uuid_models';

    protected $fillable = ['uuid', 'name'];
}
