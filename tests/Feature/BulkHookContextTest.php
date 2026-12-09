<?php

namespace Mylekha\RecordApi\Tests\Feature;

use RuntimeException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Mylekha\RecordApi\Tests\TestCase;
use Mylekha\RecordApi\Types\RecordTablePublic;
use Mylekha\RecordApi\Types\RecordTableTriggerType;
use Mylekha\RecordApi\Types\RecordTableType;
use Mylekha\RecordApi\Utilities\SchemaRegistryUtils;

// ---------------------------------------------------------------------------
// A spy whose before-hooks are typed exactly as documented: (Request, string, array $context).
// ---------------------------------------------------------------------------

class BulkContextHookSpy
{
    /** @var list<array{0: string, 1: array}> */
    public static array $calls = [];

    public static function reset(): void
    {
        self::$calls = [];
    }

    public static function beforeUpdate(Request $request, string $table, array $context): void
    {
        self::$calls[] = ['beforeUpdate', $context];
    }

    public static function beforeDelete(Request $request, string $table, array $context): void
    {
        self::$calls[] = ['beforeDelete', $context];
    }

    public static function contextOf(string $hook): array
    {
        foreach (self::$calls as [$name, $context]) {
            if ($name === $hook) {
                return $context;
            }
        }

        throw new RuntimeException($hook . ' was not called');
    }
}

// ---------------------------------------------------------------------------

/**
 * The bulk update and delete paths call beforeUpdate / beforeDelete with the same context array as the
 * single-record path (`id`, the tenant column, and for updates the row as `item`), so a hook typed
 * `array $context` works on every route. Before 1.3.1 they passed the bare id (and the row as a fourth
 * argument), so such a hook threw a TypeError and the bulk request answered 500.
 */
class BulkHookContextTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        BulkContextHookSpy::reset();

        Schema::create('widgets', function (Blueprint $table): void {
            $table->id();
            $table->string('sku')->unique();
            $table->string('name');
            $table->timestamps();
        });

        Config::set('record.tables', [
            'widgets' => new RecordTableType(
                table: 'widgets',
                public: new RecordTablePublic(read: true, write: true),
                beforeUpdate: new RecordTableTriggerType(class: BulkContextHookSpy::class, functionName: 'beforeUpdate'),
                beforeDelete: new RecordTableTriggerType(class: BulkContextHookSpy::class, functionName: 'beforeDelete'),
            ),
        ]);
        SchemaRegistryUtils::refresh();
    }

    private function seedWidget(string $sku = 'W-1', string $name = 'Old'): int
    {
        return DB::table('widgets')->insertGetId(['sku' => $sku, 'name' => $name, 'created_at' => now(), 'updated_at' => now()]);
    }

    private function assertUpdateContext(int $id): void
    {
        $context = BulkContextHookSpy::contextOf('beforeUpdate');
        $this->assertSame($id, (int) $context['id']);
        $this->assertArrayHasKey('tenant_id', $context);
        $this->assertSame('New', $context['item']['name']);
    }

    /** @test */
    public function bulk_update_item_calls_before_update_with_the_context_array(): void
    {
        $id = $this->seedWidget();

        $this->postJson('/api/widgets/bulk', ['items' => [['operation' => 'update', 'id' => $id, 'name' => 'New']]])
            ->assertStatus(200);

        $this->assertUpdateContext($id);
        $this->assertDatabaseHas('widgets', ['id' => $id, 'name' => 'New']);
    }

    /** @test */
    public function bulk_delete_item_calls_before_delete_with_the_context_array(): void
    {
        $id = $this->seedWidget();

        $this->postJson('/api/widgets/bulk', ['items' => [['operation' => 'delete', 'id' => $id]]])
            ->assertStatus(200);

        $this->assertSame($id, (int) BulkContextHookSpy::contextOf('beforeDelete')['id']);
        $this->assertDatabaseMissing('widgets', ['id' => $id]);
    }

    /** @test */
    public function bulk_update_endpoint_calls_before_update_with_the_context_array(): void
    {
        $id = $this->seedWidget();

        $this->postJson('/api/widgets/bulk/update', [['id' => $id, 'name' => 'New']])->assertStatus(200);

        $this->assertUpdateContext($id);
        $this->assertDatabaseHas('widgets', ['id' => $id, 'name' => 'New']);
    }

    /** @test */
    public function bulk_delete_endpoint_calls_before_delete_with_the_context_array(): void
    {
        $id = $this->seedWidget();

        $this->postJson('/api/widgets/bulk/delete', [['id' => $id]])->assertStatus(200);

        $this->assertSame($id, (int) BulkContextHookSpy::contextOf('beforeDelete')['id']);
        $this->assertDatabaseMissing('widgets', ['id' => $id]);
    }

    /** @test */
    public function bulk_upsert_of_an_existing_row_calls_before_update_with_the_context_array(): void
    {
        $id = $this->seedWidget();

        $this->postJson('/api/widgets/bulk/upsert?match_on=sku', [['sku' => 'W-1', 'name' => 'New']])->assertStatus(200);

        $this->assertUpdateContext($id);
    }

    /** @test */
    public function bulk_operation_upsert_of_an_existing_row_calls_before_update_with_the_context_array(): void
    {
        $id = $this->seedWidget();

        $this->postJson('/api/widgets/bulk?match_on=sku', ['items' => [['operation' => 'upsert', 'sku' => 'W-1', 'name' => 'New']]])
            ->assertStatus(200);

        $this->assertUpdateContext($id);
    }

    /** @test */
    public function an_error_inside_a_bulk_batch_rolls_back_and_leaves_no_transaction_open(): void
    {
        $level = DB::transactionLevel();

        // the second item is not an object: a TypeError (an Error, not an Exception) after the first row was written
        $response = $this->postJson('/api/widgets/bulk', ['items' => [['operation' => 'create', 'sku' => 'W-9', 'name' => 'Nine'], 'not-an-object']]);

        $this->assertSame(500, $response->status());
        $this->assertSame($level, DB::transactionLevel());
        $this->assertDatabaseMissing('widgets', ['sku' => 'W-9']);
    }
}
