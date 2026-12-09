<?php

namespace Mylekha\RecordApi\Tests\Feature;

use Illuminate\Testing\TestResponse;
use Illuminate\Contracts\Validation\Validator as ValidatorContract;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Mylekha\RecordApi\Jobs\ProcessBulkOperationJob;
use Mylekha\RecordApi\Tests\TestCase;
use Mylekha\RecordApi\Types\RecordTablePublic;
use Mylekha\RecordApi\Types\RecordTableTriggerType;
use Mylekha\RecordApi\Types\RecordTableType;
use Mylekha\RecordApi\Types\RecordValidationType;
use Mylekha\RecordApi\Utilities\SchemaRegistryUtils;

// ---------------------------------------------------------------------------
// Table validators that record what they were called with.
// ---------------------------------------------------------------------------

class BulkGadgetValidator
{
    /** @var list<array{0: string, 1: array<string, mixed>, 2: string|null}> */
    public static array $calls = [];

    public static function create(Request $request, ?string $id): ValidatorContract
    {
        self::$calls[] = ['create', $request->all(), $id];

        return Validator::make($request->all(), ['name' => ['required', 'string', 'not_in:Bad']]);
    }

    public static function update(Request $request, ?string $id): ValidatorContract
    {
        self::$calls[] = ['update', $request->all(), $id];

        return Validator::make($request->all(), ['name' => ['sometimes', 'string', 'not_in:Bad']]);
    }

    public static function delete(Request $request, ?string $id): ValidatorContract
    {
        self::$calls[] = ['delete', $request->all(), $id];

        return Validator::make(['id' => $id], ['id' => ['required', Rule::exists('gadgets', 'id')->where('locked', 0)]]);
    }
}

class BulkGadgetHooks
{
    /** @var array<string, mixed>|null */
    public static ?array $deleteContext = null;

    public static function beforeDelete(Request $request, string $table, array $context): void
    {
        self::$deleteContext = $context;
    }
}

// ---------------------------------------------------------------------------

/**
 * With `record.bulk_table_validators` on, every bulk route runs the table's createValidator / updateValidator /
 * deleteValidator on each row (the same validators the single-record routes run), with a request built from that
 * row, before anything is written or queued. Any failing row refuses the whole batch with 422, its errors keyed
 * `items.{index}.{field}`. With the key off (the default) the bulk routes skip the table validators, as before.
 */
class BulkTableValidatorsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        BulkGadgetValidator::$calls = [];
        BulkGadgetHooks::$deleteContext = null;

        Schema::create('gadgets', function (Blueprint $table): void {
            $table->id();
            $table->string('sku')->unique();
            $table->string('name');
            $table->boolean('locked')->default(false);
            $table->timestamps();
        });

        Config::set('record.bulk_table_validators', true);
        Config::set('record.tables', [
            'gadgets' => new RecordTableType(
                table: 'gadgets',
                canUpsert: true,
                public: new RecordTablePublic(read: true, write: true),
                createValidator: new RecordValidationType(class: BulkGadgetValidator::class, functionName: 'create'),
                updateValidator: new RecordValidationType(class: BulkGadgetValidator::class, functionName: 'update'),
                deleteValidator: new RecordValidationType(class: BulkGadgetValidator::class, functionName: 'delete'),
                beforeDelete: new RecordTableTriggerType(class: BulkGadgetHooks::class, functionName: 'beforeDelete'),
            ),
        ]);
        SchemaRegistryUtils::refresh();
    }

    private function seedGadget(string $sku, string $name = 'Old', bool $locked = false): int
    {
        return DB::table('gadgets')->insertGetId(['sku' => $sku, 'name' => $name, 'locked' => $locked, 'created_at' => now(), 'updated_at' => now()]);
    }

    private function assertRefused(TestResponse $response, string $errorKey): void
    {
        $response->assertStatus(422);
        $this->assertArrayHasKey($errorKey, (array) $response->json('errors'), (string) $response->getContent());
        $this->assertSame(0, DB::transactionLevel() - $this->baseTransactionLevel());
    }

    private function baseTransactionLevel(): int
    {
        return 1; // RefreshDatabase wraps each test in one transaction
    }

    /** @test */
    public function bulk_create_runs_the_create_validator_on_each_row_and_refuses_the_whole_batch(): void
    {
        $this->assertRefused(
            $this->postJson('/api/gadgets/bulk/create', [['sku' => 'G-1', 'name' => 'Good'], ['sku' => 'G-2', 'name' => 'Bad']]),
            'items.1.name'
        );

        $this->assertDatabaseCount('gadgets', 0);
        $this->assertSame([['create', ['sku' => 'G-1', 'name' => 'Good'], null], ['create', ['sku' => 'G-2', 'name' => 'Bad'], null]], BulkGadgetValidator::$calls);
    }

    /** @test */
    public function bulk_create_async_is_refused_before_anything_is_queued(): void
    {
        Queue::fake();

        $this->assertRefused($this->postJson('/api/gadgets/bulk/create', [['sku' => 'G-1', 'name' => 'Bad']], ['X-Async-Process' => '1']), 'items.0.name');

        Queue::assertNotPushed(ProcessBulkOperationJob::class);
    }

    /** @test */
    public function bulk_update_runs_the_update_validator_with_the_row_and_its_id(): void
    {
        $id = $this->seedGadget('G-1');

        $this->assertRefused($this->postJson('/api/gadgets/bulk/update', [['id' => $id, 'name' => 'Bad']]), 'items.0.name');

        $this->assertDatabaseHas('gadgets', ['id' => $id, 'name' => 'Old']);
        $this->assertSame([['update', ['id' => $id, 'name' => 'Bad'], (string) $id]], BulkGadgetValidator::$calls);
    }

    /** @test */
    public function bulk_update_async_is_refused_before_anything_is_queued(): void
    {
        Queue::fake();
        $id = $this->seedGadget('G-1');

        $this->assertRefused($this->postJson('/api/gadgets/bulk/update', [['id' => $id, 'name' => 'Bad']], ['X-Async-Process' => '1']), 'items.0.name');

        Queue::assertNotPushed(ProcessBulkOperationJob::class);
    }

    /** @test */
    public function bulk_delete_runs_the_delete_validator_and_refuses_a_locked_row(): void
    {
        $free   = $this->seedGadget('G-1');
        $locked = $this->seedGadget('G-2', locked: true);

        $this->assertRefused($this->postJson('/api/gadgets/bulk/delete', [['id' => $free], ['id' => $locked]]), 'items.1.id');

        $this->assertDatabaseCount('gadgets', 2);
        $this->assertSame(['delete', 'delete'], array_column(BulkGadgetValidator::$calls, 0));
        $this->assertSame((string) $locked, BulkGadgetValidator::$calls[1][2]);
    }

    /** @test */
    public function bulk_delete_of_bare_ids_and_async_are_validated_too(): void
    {
        Queue::fake();
        $locked = $this->seedGadget('G-2', locked: true);

        $this->assertRefused($this->postJson('/api/gadgets/bulk/delete', [$locked]), 'items.0.id');
        $this->assertRefused($this->postJson('/api/gadgets/bulk/delete', [['id' => $locked]], ['X-Async-Process' => '1']), 'items.0.id');

        Queue::assertNotPushed(ProcessBulkOperationJob::class);
        $this->assertDatabaseCount('gadgets', 1);
    }

    /** @test */
    public function bulk_upsert_runs_the_create_or_update_validator_of_the_write_it_performs(): void
    {
        $this->seedGadget('G-1');

        $this->assertRefused(
            $this->postJson('/api/gadgets/bulk/upsert?match_on=sku', [['sku' => 'G-1', 'name' => 'Fine'], ['sku' => 'G-9', 'name' => 'Bad']]),
            'items.1.name'
        );

        $this->assertSame(['update', 'create'], array_column(BulkGadgetValidator::$calls, 0));
        $this->assertDatabaseHas('gadgets', ['sku' => 'G-1', 'name' => 'Old']);
        $this->assertDatabaseMissing('gadgets', ['sku' => 'G-9']);
    }

    /** @test */
    public function the_mixed_bulk_route_validates_every_item_by_its_operation(): void
    {
        $id     = $this->seedGadget('G-1');
        $locked = $this->seedGadget('G-2', locked: true);

        $response = $this->postJson('/api/gadgets/bulk', ['items' => [
            ['operation' => 'create', 'sku' => 'G-3', 'name' => 'Good'],
            ['operation' => 'update', 'id' => $id, 'name' => 'Bad'],
            ['operation' => 'delete', 'id' => $locked],
        ]]);

        $this->assertRefused($response, 'items.1.name');
        $this->assertArrayHasKey('items.2.id', (array) $response->json('errors'));
        $this->assertSame(['create', 'update', 'delete'], array_column(BulkGadgetValidator::$calls, 0));
        $this->assertDatabaseMissing('gadgets', ['sku' => 'G-3']);
        $this->assertDatabaseHas('gadgets', ['id' => $id, 'name' => 'Old']);
        $this->assertDatabaseHas('gadgets', ['id' => $locked]);
    }

    /** @test */
    public function the_mixed_bulk_route_validates_upsert_items(): void
    {
        $response = $this->postJson('/api/gadgets/bulk?match_on=sku', ['items' => [['operation' => 'upsert', 'sku' => 'G-9', 'name' => 'Bad']]]);

        $this->assertRefused($response, 'items.0.name');
        $this->assertDatabaseMissing('gadgets', ['sku' => 'G-9']);
    }

    /** @test */
    public function a_valid_batch_is_written_on_every_route(): void
    {
        $id   = $this->seedGadget('G-1');
        $gone = $this->seedGadget('G-2');

        $this->postJson('/api/gadgets/bulk/create', [['sku' => 'G-3', 'name' => 'Good']])->assertStatus(200);
        $this->postJson('/api/gadgets/bulk/update', [['id' => $id, 'name' => 'Better']])->assertStatus(200);
        $this->postJson('/api/gadgets/bulk/upsert?match_on=sku', [['sku' => 'G-4', 'name' => 'Up']])->assertStatus(200);
        $this->postJson('/api/gadgets/bulk', ['items' => [['operation' => 'create', 'sku' => 'G-5', 'name' => 'Mixed']]])->assertStatus(200);
        $this->postJson('/api/gadgets/bulk/delete', [['id' => $gone]])->assertStatus(200);

        $this->assertDatabaseHas('gadgets', ['sku' => 'G-3']);
        $this->assertDatabaseHas('gadgets', ['id' => $id, 'name' => 'Better']);
        $this->assertDatabaseHas('gadgets', ['sku' => 'G-4']);
        $this->assertDatabaseHas('gadgets', ['sku' => 'G-5']);
        $this->assertDatabaseMissing('gadgets', ['id' => $gone]);
    }

    /** @test */
    public function bulk_delete_passes_the_current_row_as_record_like_the_single_delete(): void
    {
        $id = $this->seedGadget('G-1', 'Kept');

        $this->postJson('/api/gadgets/bulk/delete', [['id' => $id]])->assertStatus(200);

        $this->assertSame($id, (int) BulkGadgetHooks::$deleteContext['id']);
        $this->assertSame('Kept', BulkGadgetHooks::$deleteContext['record']->name ?? null);
    }

    /** @test */
    public function the_mixed_bulk_delete_item_passes_the_record_too(): void
    {
        $id = $this->seedGadget('G-1', 'Kept');

        $this->postJson('/api/gadgets/bulk', ['items' => [['operation' => 'delete', 'id' => $id]]])->assertStatus(200);

        $this->assertSame('Kept', BulkGadgetHooks::$deleteContext['record']->name ?? null);
    }

    /** @test */
    public function with_the_key_off_the_bulk_routes_skip_the_table_validators_as_before(): void
    {
        Config::set('record.bulk_table_validators', false);

        $this->postJson('/api/gadgets/bulk/create', [['sku' => 'G-1', 'name' => 'Bad']])->assertStatus(200);

        $this->assertDatabaseHas('gadgets', ['sku' => 'G-1', 'name' => 'Bad']);
        $this->assertSame([], BulkGadgetValidator::$calls);
    }
}
