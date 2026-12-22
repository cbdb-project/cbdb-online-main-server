<?php

namespace Tests\Feature;

use App\Models\Operation;
use App\Models\User;
use App\Services\Mutations\CodeTableCreateHandler;
use App\Services\Mutations\ConfigCodeTableMutationHandler;
use App\Services\Mutations\EntityAggregate\SocialInstitutionAggregateDefinition;
use App\Services\Mutations\MutationHandlerRegistry;
use App\Services\Mutations\MutationReadService;
use App\Support\VariantLabelMap;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * 社會機構類型（SOCIAL_INSTITUTION_TYPES）與人物與社會機構關係角色（BIOG_INST_CODES）的
 * v2 寫入／讀回（docs/SOCIAL_INST_TYPES_BIOG_INST_CODES_V2_WRITE_PLAN.md）。
 *
 * 兩表結構相同：smallint 主鍵、文字欄皆 varchar(255) NULL、無稽核欄。項目組會明確指定代碼，
 * 所以「指定碼照用、撞號 409」是主路徑，自動配發是備援。
 */
class ApiV2MutateSocialInstTypesAndBiogInstCodesTest extends TestCase {
    /** 人物子資源 BIOG_INST_DATA 與 social-institution 實體聚合的別名：本次新增的別名不可與之撞名。 */
    private const RESERVED_ALIASES = [
        'social_institutions', 'socialinstitution', 'social_institution', 'biog_inst_data',
        'social-institution', 'social-institutions', 'social-institution-load', 'socialinst-load',
    ];

    private const ALIASES = [
        'SOCIAL_INSTITUTION_TYPES' => ['social-institution-types', 'social_institution_types', 'socialinstitutiontypes'],
        'BIOG_INST_CODES' => ['biog-inst-codes', 'biog_inst_codes', 'bioginstcodes'],
    ];

    protected function setUp(): void {
        parent::setUp();

        config()->set('app.env', 'testing');
        $this->app['env'] = 'testing';
        config()->set('prometheus.enabled', false);
        config()->set('prometheus.storage_adapter', 'memory');
        config()->set('database.default', 'sqlite');
        config()->set('database.connections.sqlite.database', ':memory:');
        DB::purge('sqlite');
        DB::setDefaultConnection('sqlite');
        DB::reconnect('sqlite');

        $this->createSupportTables();
        $this->createCodeTables();
    }

    protected function tearDown(): void {
        foreach ([
            'SOCIAL_INSTITUTION_TYPES', 'BIOG_INST_CODES', 'DYNASTIES', 'ADDR_CODES', 'TEXT_CODES',
            'char_variant_map', 'audit_log', 'operations', 'users',
        ] as $t) {
            Schema::dropIfExists($t);
        }
        parent::tearDown();
    }

    protected function createSupportTables(): void {
        Schema::create('users', function (Blueprint $table) {
            $table->increments('id');
            $table->string('name')->nullable();
            $table->string('email')->unique();
            $table->string('password')->nullable();
            $table->string('confirmation_token')->nullable();
            $table->integer('is_active')->default(0);
            $table->integer('is_admin')->default(0);
            $table->rememberToken();
            $table->timestamps();
        });

        Schema::create('operations', function (Blueprint $table) {
            $table->increments('id');
            $table->integer('user_id')->nullable();
            $table->integer('c_personid')->default(0);
            $table->integer('op_type');
            $table->string('resource');
            $table->string('resource_id')->nullable();
            $table->longText('resource_data')->nullable();
            $table->longText('resource_original')->nullable();
            $table->integer('crowdsourcing_status')->default(0);
            $table->timestamps();
        });

        Schema::create('audit_log', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->dateTime('occurred_at');
            $table->dateTime('created_at');
            $table->string('table_name', 64);
            $table->string('operation', 16);
            $table->string('actor_type', 32);
            $table->string('actor_id', 128);
            $table->string('operation_id', 64);
            $table->text('row_pk');
            $table->string('row_pk_text', 512)->nullable();
            $table->longText('old_data')->nullable();
            $table->longText('new_data')->nullable();
        });
    }

    /** 型別比照 prod（2025_01_01 baseline）：smallint 主鍵、三／二個 varchar(255) NULL，無稽核欄。 */
    protected function createCodeTables(): void {
        DB::statement('CREATE TABLE "SOCIAL_INSTITUTION_TYPES" (
            "c_inst_type_code" smallint NOT NULL PRIMARY KEY,
            "c_inst_type_py" varchar(255) NULL,
            "c_inst_type_hz" varchar(255) NULL
        )');
        DB::statement('CREATE TABLE "BIOG_INST_CODES" (
            "c_bi_role_code" smallint NOT NULL PRIMARY KEY,
            "c_bi_role_desc" varchar(255) NULL,
            "c_bi_role_chn" varchar(255) NULL,
            "c_notes" varchar(255) NULL
        )');
    }

    /** 只有需要驗落地替換的案例才建。 */
    protected function createCharVariantMap(): void {
        Schema::create('char_variant_map', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->string('c_variant_char', 10)->unique();
            $table->string('c_reference_char', 10);
            $table->tinyInteger('c_strict_excluded')->default(0);
            $table->string('c_notes')->nullable();
            $table->timestamps();
        });

        DB::table('char_variant_map')->insert([
            ['c_variant_char' => '淸', 'c_reference_char' => '清', 'c_strict_excluded' => 0],
        ]);
        \App\Services\CharVariantMapService::reset();
    }

    protected function makeUser(int $status = User::STATUS_ACTIVE, int $role = User::ROLE_REGULAR, string $email = 'instcodes@example.com'): User {
        return User::forceCreate([
            'name' => '機構代碼編輯者',
            'email' => $email,
            'confirmation_token' => 'token-' . $email,
            'is_active' => $status,
            'is_admin' => $role,
        ]);
    }

    /** @param array<string,mixed> $pk @param array<string,mixed> $changes */
    protected function create(string $resource, array $pk, array $changes, string $mode = 'direct') {
        return $this->postJson('/api/v2/create', [
            'resource' => $resource,
            'person_id' => 0,
            'mode' => $mode,
            'target' => ['pk' => $pk],
            'changes' => $changes,
        ]);
    }

    /** @param array<string,mixed> $pk @param array<string,mixed> $changes */
    protected function update(string $resource, array $pk, array $changes, string $mode = 'direct') {
        return $this->postJson('/api/v2/mutate', [
            'resource' => $resource,
            'person_id' => 0,
            'mode' => $mode,
            'operation' => 'update',
            'target' => ['pk' => $pk],
            'changes' => $changes,
        ]);
    }

    /** @param array<string,mixed> $pk */
    protected function readBack(string $resource, array $pk) {
        return $this->postJson('/api/v2/get', [
            'resource' => $resource,
            'person_id' => 0,
            'target' => ['pk' => $pk],
        ]);
    }

    /** @return array<string,array{0:string,1:string,2:string,3:array<string,string>}> */
    public static function tables(): array {
        return [
            'SOCIAL_INSTITUTION_TYPES' => [
                'SOCIAL_INSTITUTION_TYPES', 'social-institution-types', 'c_inst_type_code',
                ['c_inst_type_py' => 'academy (shuyuan 書院)', 'c_inst_type_hz' => '書院、精舍'],
            ],
            'BIOG_INST_CODES' => [
                'BIOG_INST_CODES', 'biog-inst-codes', 'c_bi_role_code',
                ['c_bi_role_desc' => 'headmaster (shanzhang 山長)', 'c_bi_role_chn' => '山長/院長', 'c_notes' => '項目組定碼'],
            ],
        ];
    }

    // ---- create ----

    #[Test]
    #[DataProvider('tables')]
    public function create_with_explicit_code_writes_row_operation_and_audit(string $table, string $resource, string $key, array $fields): void {
        $this->actingAs($this->makeUser());

        $response = $this->create($resource, [$key => 7], $fields)
            ->assertOk()
            ->assertJson([
                'ok' => true,
                'resource' => $resource,
                'operation' => 'create',
                'result' => ['pk' => [$key => 7], 'status' => 'created'],
            ]);

        $this->assertDatabaseHas($table, [$key => 7] + $fields);
        $this->assertSame([$key => 7] + $fields, array_intersect_key((array) $response->json('result.row'), [$key => 1] + $fields));
        $this->assertDatabaseHas('operations', [
            'resource' => $table,
            'op_type' => Operation::TYPE_CREATE,
            'c_personid' => 0,
            'resource_id' => "{$key}=7",
        ]);
        $this->assertDatabaseHas('audit_log', ['table_name' => $table, 'operation' => 'INSERT']);
    }

    #[Test]
    #[DataProvider('tables')]
    public function every_alias_creates_and_updates_the_same_table(string $table, string $resource, string $key, array $fields): void {
        $this->actingAs($this->makeUser());
        $labelColumn = $table === 'BIOG_INST_CODES' ? 'c_bi_role_chn' : 'c_inst_type_hz';

        foreach (self::ALIASES[$table] as $i => $alias) {
            $this->create($alias, [$key => 26 + $i], [$labelColumn => "別名{$i}"])
                ->assertOk()
                ->assertJson(['resource' => $resource, 'result' => ['pk' => [$key => 26 + $i]]]);
            $this->update($alias, [$key => 26 + $i], [$labelColumn => "改名{$i}"])->assertOk();
        }

        $this->assertSame(3, DB::table($table)->count());
        $this->assertSame('改名2', DB::table($table)->where($key, 28)->value($labelColumn));
    }

    #[Test]
    public function aliases_do_not_collide_with_the_person_subresource_or_the_entity_aggregate(): void {
        $registry = app(MutationHandlerRegistry::class);
        $reader = app(MutationReadService::class);

        foreach (self::ALIASES as $table => $aliases) {
            $this->assertSame([], array_values(array_intersect($aliases, self::RESERVED_ALIASES)), $table);
            foreach ($aliases as $alias) {
                $this->assertInstanceOf(CodeTableCreateHandler::class, $registry->resolve($alias, 'direct', 'create'), $alias);
                $this->assertInstanceOf(ConfigCodeTableMutationHandler::class, $registry->resolve($alias, 'direct', 'update'), $alias);
                $this->assertSame($table, $reader->resolve($alias)['table'] ?? null, $alias);
            }
        }

        // 反向：保留別名不可被分派到本次的代碼表。
        foreach (self::RESERVED_ALIASES as $alias) {
            $this->assertNotInstanceOf(CodeTableCreateHandler::class, $registry->resolve($alias, 'direct', 'create'), $alias);
            $this->assertNotContains($reader->resolve($alias)['table'] ?? null, ['SOCIAL_INSTITUTION_TYPES', 'BIOG_INST_CODES'], $alias);
        }
    }

    #[Test]
    #[DataProvider('tables')]
    public function explicit_code_collision_returns_409_and_keeps_the_original(string $table, string $resource, string $key, array $fields): void {
        $this->actingAs($this->makeUser());
        DB::table($table)->insert([$key => 9] + array_map(static fn () => '原值', $fields));

        $this->create($resource, [$key => 9], $fields)
            ->assertStatus(409)
            ->assertJsonPath('errors', ['target.pk' => ['conflict']]);

        $this->assertSame(1, DB::table($table)->count());
        $this->assertDatabaseCount('operations', 0);
        $this->assertDatabaseCount('audit_log', 0);
    }

    #[Test]
    #[DataProvider('tables')]
    public function omitted_code_is_auto_assigned_after_the_current_maximum(string $table, string $resource, string $key, array $fields): void {
        $this->actingAs($this->makeUser());
        DB::table($table)->insert([[$key => 6], [$key => 31]]);

        $this->create($resource, [], [])->assertOk()->assertJsonPath("result.pk.{$key}", 32);
    }

    #[Test]
    #[DataProvider('tables')]
    public function code_out_of_smallint_range_is_rejected(string $table, string $resource, string $key, array $fields): void {
        $this->actingAs($this->makeUser());

        $this->create($resource, [$key => 40000], [])
            ->assertStatus(422)
            ->assertJsonPath('errors', ["target.pk.{$key}" => ['out_of_range:-32768..32767']]);
        $this->assertSame(0, DB::table($table)->count());
    }

    #[Test]
    #[DataProvider('tables')]
    public function unknown_field_is_rejected_with_422(string $table, string $resource, string $key, array $fields): void {
        $this->actingAs($this->makeUser());

        $this->create($resource, [$key => 10], ['c_created_by' => 'someone', 'c_bogus' => 'x'])
            ->assertStatus(422)
            ->assertJsonPath('errors.changes.0', 'disallowed_fields: c_created_by, c_bogus');
        $this->assertSame(0, DB::table($table)->count());
    }

    #[Test]
    #[DataProvider('tables')]
    public function delete_stays_disabled(string $table, string $resource, string $key, array $fields): void {
        $this->actingAs($this->makeUser(User::STATUS_ACTIVE, User::ROLE_SUPER_ADMIN));
        DB::table($table)->insert([$key => 11]);

        $this->postJson('/api/v2/delete', [
            'resource' => $resource,
            'person_id' => 0,
            'mode' => 'direct',
            'target' => ['pk' => [$key => 11]],
        ])->assertStatus(403);

        $this->assertDatabaseHas($table, [$key => 11]);
    }

    #[Test]
    #[DataProvider('tables')]
    public function inactive_user_cannot_create_and_proposal_create_is_unsupported(string $table, string $resource, string $key, array $fields): void {
        $this->actingAs($this->makeUser(User::STATUS_INACTIVE, User::ROLE_REGULAR, 'inactive@example.com'));
        $this->create($resource, [], [])->assertStatus(403);

        $this->actingAs($this->makeUser(User::STATUS_ACTIVE, User::ROLE_CROWDSOURCING, 'crowd@example.com'));
        $this->create($resource, [], [], 'proposal')->assertStatus(501);

        $this->assertSame(0, DB::table($table)->count());
    }

    // ---- update ----

    #[Test]
    #[DataProvider('tables')]
    public function update_accepts_every_creatable_field_and_records_audit(string $table, string $resource, string $key, array $fields): void {
        $this->actingAs($this->makeUser());
        DB::table($table)->insert([$key => 8] + array_map(static fn () => '舊值', $fields));

        $this->update($resource, [$key => 8], $fields)->assertOk();

        $this->assertDatabaseHas($table, [$key => 8] + $fields);
        $this->assertDatabaseHas('operations', ['resource' => $table, 'op_type' => Operation::TYPE_UPDATE]);
        $this->assertDatabaseHas('audit_log', ['table_name' => $table, 'operation' => 'UPDATE']);
    }

    #[Test]
    #[DataProvider('tables')]
    public function update_rejects_the_primary_key_and_unknown_fields(string $table, string $resource, string $key, array $fields): void {
        $this->actingAs($this->makeUser());
        DB::table($table)->insert([$key => 8]);

        $this->update($resource, [$key => 8], [$key => 99])->assertStatus(422);
        $this->update($resource, [$key => 8], ['c_bogus' => 'x'])->assertStatus(422);

        $this->assertDatabaseHas($table, [$key => 8]);
        $this->assertDatabaseMissing($table, [$key => 99]);
    }

    #[Test]
    public function update_proposal_is_queued_without_touching_the_row(): void {
        $this->actingAs($this->makeUser(User::STATUS_ACTIVE, User::ROLE_CROWDSOURCING, 'proposal@example.com'));
        DB::table('BIOG_INST_CODES')->insert(['c_bi_role_code' => 27, 'c_bi_role_chn' => '原名']);

        $this->update('biog-inst-codes', ['c_bi_role_code' => 27], ['c_bi_role_chn' => '提案名'], 'proposal')->assertOk();

        $this->assertSame('原名', DB::table('BIOG_INST_CODES')->where('c_bi_role_code', 27)->value('c_bi_role_chn'));
        $this->assertDatabaseHas('operations', ['resource' => 'BIOG_INST_CODES', 'op_type' => Operation::TYPE_PROPOSAL_UPDATE]);
    }

    // ---- 拼音 tier ----

    #[Test]
    public function english_descriptions_are_registered_as_tier2_mixed_columns(): void {
        // Tier 2 只驅動 /codes 編輯器的 ü 彈窗與 migrate 指令，API 測不到；直接釘 config。
        $byTable = collect(config('code_table_mutations.tables'))->keyBy('table');

        $this->assertSame([], $byTable['SOCIAL_INSTITUTION_TYPES']['tier1_fields']);
        $this->assertSame(['c_inst_type_py'], $byTable['SOCIAL_INSTITUTION_TYPES']['tier2_fields']);
        $this->assertSame([], $byTable['BIOG_INST_CODES']['tier1_fields']);
        $this->assertSame(['c_bi_role_desc'], $byTable['BIOG_INST_CODES']['tier2_fields']);
    }

    #[Test]
    #[DataProvider('tables')]
    public function english_description_is_not_silently_pinyin_normalized(string $table, string $resource, string $key, array $fields): void {
        // 用 Tier 1 規則一定會轉的 `lv`／`nv`（c_inst_type_py 原本在 Tier 1，這條在改之前是紅的）。
        $this->actingAs($this->makeUser());
        $column = $table === 'BIOG_INST_CODES' ? 'c_bi_role_desc' : 'c_inst_type_py';

        $this->create($resource, [$key => 30], [$column => 'lv'])->assertOk();
        $this->assertSame('lv', DB::table($table)->where($key, 30)->value($column));

        $this->update($resource, [$key => 30], [$column => 'nv shi'])->assertOk();
        $this->assertSame('nv shi', DB::table($table)->where($key, 30)->value($column));
    }

    // ---- 異體字落地替換與分隔符 ----

    #[Test]
    public function variant_replacement_keeps_slash_and_ideographic_comma_separators(): void {
        $this->createCharVariantMap();
        $this->actingAs($this->makeUser());

        $response = $this->create('biog-inst-codes', ['c_bi_role_code' => 29], ['c_bi_role_chn' => '淸修/山長'])->assertOk();
        $this->assertSame('清修/山長', DB::table('BIOG_INST_CODES')->where('c_bi_role_code', 29)->value('c_bi_role_chn'));
        $this->assertNotEmpty($response->json('notices'), '替換發生了卻沒有回 notices（AGENTS §1.3）');

        $this->create('social-institution-types', ['c_inst_type_code' => 29], ['c_inst_type_hz' => '淸修院、精舍'])->assertOk();
        $this->assertSame('清修院、精舍', DB::table('SOCIAL_INSTITUTION_TYPES')->where('c_inst_type_code', 29)->value('c_inst_type_hz'));
    }

    #[Test]
    public function variant_label_map_treats_a_separated_label_as_one_key(): void {
        // 「書院、精舍」是一個類型名稱，不是兩個：對照表不可切分，也不可改動分隔符。
        $this->createCharVariantMap();

        [$map, $codes] = VariantLabelMap::build(
            [['書院、精舍', 7], ['淸修/院', 8]],
            'SOCIAL_INSTITUTION_TYPES',
            'c_inst_type_hz'
        );

        $this->assertSame(['書院、精舍' => 7, '清修/院' => 8], $map);
        $this->assertSame([7, 8], $codes);
        $this->assertNull(VariantLabelMap::lookup($map, '書院', 'SOCIAL_INSTITUTION_TYPES', 'c_inst_type_hz'));
        $this->assertSame(8, VariantLabelMap::lookup($map, '淸修/院', 'SOCIAL_INSTITUTION_TYPES', 'c_inst_type_hz'));
    }

    // ---- 名稱查重 ----

    #[Test]
    #[DataProvider('tables')]
    public function create_with_an_existing_name_returns_409_and_writes_nothing(string $table, string $resource, string $key, array $fields): void {
        $this->actingAs($this->makeUser());
        $labelColumn = $table === 'BIOG_INST_CODES' ? 'c_bi_role_chn' : 'c_inst_type_hz';
        DB::table($table)->insert([$key => 3, $labelColumn => $fields[$labelColumn]]);

        $this->create($resource, [$key => 7], $fields)
            ->assertStatus(409)
            ->assertJsonPath('errors', ["changes.{$labelColumn}" => ["duplicate_of:{$key}=3"]]);

        $this->assertSame(1, DB::table($table)->count());
        $this->assertDatabaseCount('operations', 0);
        $this->assertDatabaseCount('audit_log', 0);

        // 不同名稱照常新增；名稱欄空白（NULL）不查重，可以有多列。
        $this->create($resource, [$key => 8], [$labelColumn => '另一個名稱'])->assertOk();
        $this->create($resource, [$key => 9], [])->assertOk();
        $this->create($resource, [$key => 10], [])->assertOk();
    }

    #[Test]
    public function duplicate_check_sees_through_variant_forms_in_both_directions(): void {
        // 既有列存變體形「淸」（D6 不回溯），新輸入是參考形「清」——精確比對會漏掉。
        $this->createCharVariantMap();
        $this->actingAs($this->makeUser());
        DB::table('SOCIAL_INSTITUTION_TYPES')->insert(['c_inst_type_code' => 1, 'c_inst_type_hz' => '淸修院']);
        DB::table('BIOG_INST_CODES')->insert(['c_bi_role_code' => 1, 'c_bi_role_chn' => '清修/山長']);

        $this->create('social-institution-types', ['c_inst_type_code' => 7], ['c_inst_type_hz' => '清修院'])
            ->assertStatus(409)
            ->assertJsonPath('errors', ['changes.c_inst_type_hz' => ['duplicate_of:c_inst_type_code=1']]);

        // 反方向：輸入變體形、既有是參考形。被擋下時也要告訴使用者字被正規化了。
        $response = $this->create('biog-inst-codes', ['c_bi_role_code' => 7], ['c_bi_role_chn' => '淸修/山長'])
            ->assertStatus(409)
            ->assertJsonPath('errors', ['changes.c_bi_role_chn' => ['duplicate_of:c_bi_role_code=1']]);
        $this->assertNotEmpty($response->json('notices'), '409 也要掛替換通知（AGENTS §1.3）');

        $this->assertSame(1, DB::table('SOCIAL_INSTITUTION_TYPES')->count());
        $this->assertSame(1, DB::table('BIOG_INST_CODES')->count());
    }

    #[Test]
    public function institution_type_english_label_is_also_deduplicated(): void {
        // c_inst_type_py 同樣是社會機構匯入的「類型標籤」：同一英文名對應兩個類型時，
        // 用它查只會命中較小的代碼（VariantLabelMap 取最小），所以新增時一併查重。
        $this->actingAs($this->makeUser());
        DB::table('SOCIAL_INSTITUTION_TYPES')->insert(['c_inst_type_code' => 1, 'c_inst_type_hz' => '書院', 'c_inst_type_py' => 'academy (shuyuan)']);

        $this->create('social-institution-types', ['c_inst_type_code' => 7], ['c_inst_type_hz' => '精舍', 'c_inst_type_py' => 'academy (shuyuan)'])
            ->assertStatus(409)
            ->assertJsonPath('errors', ['changes.c_inst_type_py' => ['duplicate_of:c_inst_type_code=1']]);
        $this->assertSame(1, DB::table('SOCIAL_INSTITUTION_TYPES')->count());

        // 兩欄都撞時只回報 c_inst_type_hz（API.md 承諾的順序）。
        $this->create('social-institution-types', ['c_inst_type_code' => 7], ['c_inst_type_hz' => '書院', 'c_inst_type_py' => 'academy (shuyuan)'])
            ->assertStatus(409)
            ->assertJsonPath('errors', ['changes.c_inst_type_hz' => ['duplicate_of:c_inst_type_code=1']]);

        $this->create('social-institution-types', ['c_inst_type_code' => 7], ['c_inst_type_hz' => '精舍', 'c_inst_type_py' => 'abode (jingshe)'])
            ->assertOk();
    }

    #[Test]
    public function duplicate_check_only_applies_to_the_registered_label_column(): void {
        // 英文描述與註記不查重：同一英譯對應兩個不同中文角色是合法的。
        $this->actingAs($this->makeUser());
        DB::table('BIOG_INST_CODES')->insert(['c_bi_role_code' => 1, 'c_bi_role_chn' => '山長', 'c_bi_role_desc' => 'head', 'c_notes' => 'n']);

        $this->create('biog-inst-codes', ['c_bi_role_code' => 2], ['c_bi_role_chn' => '院長', 'c_bi_role_desc' => 'head', 'c_notes' => 'n'])
            ->assertOk();
    }

    // ---- 讀回 ----

    #[Test]
    #[DataProvider('tables')]
    public function get_reads_back_a_created_row_and_404s_for_a_missing_one(string $table, string $resource, string $key, array $fields): void {
        $this->actingAs($this->makeUser());
        $this->create($resource, [$key => 31], $fields)->assertOk();

        foreach (self::ALIASES[$table] as $alias) {
            $this->readBack($alias, [$key => 31])
                ->assertOk()
                ->assertJsonPath('resource', $resource)
                ->assertJsonPath('operation', 'get')
                ->assertJsonPath('result.row', [$key => 31] + $fields);
        }
        $this->readBack($resource, [$key => '31'])->assertOk();

        $this->readBack($resource, [$key => 32])->assertNotFound();
    }

    #[Test]
    #[DataProvider('tables')]
    public function get_rejects_non_numeric_keys_instead_of_coercing_them(string $table, string $resource, string $key, array $fields): void {
        $this->actingAs($this->makeUser());
        DB::table($table)->insert([$key => 7]);

        // MariaDB 會把 '7abc' 當 7 比較；嚴格主鍵要 422 而不是回第 7 列。
        foreach (['7abc', '7.0', 'abc', ''] as $bad) {
            $this->readBack($resource, [$key => $bad])->assertStatus(422);
        }
    }

    #[Test]
    public function get_requires_an_active_user(): void {
        $this->readBack('biog-inst-codes', ['c_bi_role_code' => 1])->assertStatus(401);

        $this->actingAs($this->makeUser(User::STATUS_INACTIVE));
        $this->readBack('biog-inst-codes', ['c_bi_role_code' => 1])->assertStatus(403);
    }

    // ---- 新類型立即可見 ----

    #[Test]
    public function social_institution_aggregate_sees_a_type_created_earlier_in_the_same_request(): void {
        // MutationHandlerRegistry 一次請求只建一組 handler：同一個 batch_mutate 裡前面的 item
        // 若已建好類型對照的 memo，後面剛新增的類型會被判 invalid。
        Schema::create('DYNASTIES', function (Blueprint $table) {
            $table->integer('c_dy')->primary();
            $table->string('c_dynasty_chn')->nullable();
        });
        Schema::create('ADDR_CODES', fn (Blueprint $table) => $table->integer('c_addr_id')->primary());
        Schema::create('TEXT_CODES', fn (Blueprint $table) => $table->integer('c_textid')->primary());
        DB::table('DYNASTIES')->insert(['c_dy' => 15, 'c_dynasty_chn' => '宋']);
        DB::table('ADDR_CODES')->insert(['c_addr_id' => 100]);
        DB::table('TEXT_CODES')->insert(['c_textid' => 200]);

        $definition = app(SocialInstitutionAggregateDefinition::class);
        $changes = ['name' => '某書院', 'type_code' => 26, 'dynasty_code' => 15, 'addr_id' => 100, 'source_id' => 200];

        [$errors] = $definition->validate('create', $changes);
        $this->assertSame(['type' => ['invalid']], $errors);

        $this->actingAs($this->makeUser());
        $this->create('social-institution-types', ['c_inst_type_code' => 26], ['c_inst_type_hz' => '義學'])->assertOk();

        [$errors, $input] = $definition->validate('create', $changes);
        $this->assertSame([], $errors);
        $this->assertSame(26, $input['type_code']);

        // 以標籤查也立即命中。
        [$errors, $input] = $definition->validate('create', ['type_label' => '義學'] + array_diff_key($changes, ['type_code' => 1]));
        $this->assertSame([], $errors);
        $this->assertSame(26, $input['type_code']);
    }
}
