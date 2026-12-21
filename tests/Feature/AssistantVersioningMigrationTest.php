<?php

declare(strict_types=1);

namespace Tests\Feature;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use App\Services\Assistant\Repositories\AssistantRepository;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Schema;
use MigrateAssistantsToIdentityAndContentRows;
use PHPUnit\Framework\Attributes\CoversNothing;
use Tests\TestCase;

/**
 * The schema surgery needs foreign keys switchable, which SQLite refuses
 * inside a transaction; {@see tearDown()} restores the fully migrated schema
 * the following tests rely on.
 */
#[CoversNothing]
class AssistantVersioningMigrationTest extends TestCase
{
    private const TOUCHED_TABLES = [
        'assistants',
        'assistant_versions',
        'assistant_reviews',
        'assistant_attachments',
        'assistant_tools',
        'assistant_tag',
        'assistant_setting_values',
        'assistant_avatars',
        'assistant_user_prompts',
        'assistant_submission_blocks',
        'assistant_review_flags',
        'assistant_review_flag_comments',
    ];

    protected function setUp(): void
    {
        parent::setUp();

        $this->dropAllTables();
    }

    protected function tearDown(): void
    {
        $this->dropAllTables();
        $exit = $this->artisan('migrate', ['--force' => true])->run();
        self::assertSame(0, $exit, 'The shared test schema must be restored for the following tests.');
        $this->app[Kernel::class]->setArtisan(null);

        parent::tearDown();
    }

    public function testFreshInstallIsNoOp(): void
    {
        $this->buildBaseSupportTables();
        (require database_path('migrations/2026_08_28_000001_create_assistants.php'))->up();

        $beforeColumns = Schema::getColumnListing('assistants');
        $this->transform()->up();

        self::assertSame($beforeColumns, Schema::getColumnListing('assistants'));
        self::assertFalse(Schema::hasTable('_assistants_migration_backup'));
        self::assertFalse(Schema::hasTable('_assistant_reviews_migration_backup'));
        self::assertFalse(Schema::hasTable('_assistant_versions_migration_backup'));
    }

    public function testCatchUpFromDeployedLernkiProdShape(): void
    {
        $this->buildDeployedProdSchema();
        $this->seedDeployedProdData();

        $migration = $this->transform();
        $migration->up();

        // Backup tables cleaned up.
        self::assertFalse(Schema::hasTable('_assistants_migration_backup'));
        self::assertFalse(Schema::hasTable('_assistant_reviews_migration_backup'));
        self::assertFalse(Schema::hasTable('_assistant_versions_migration_backup'));

        // Exactly one content row per old assistant (4 assistants).
        $versions = DB::table('assistant_versions')->orderBy('assistant_id')->get()->keyBy('assistant_id');
        self::assertCount(4, $versions);

        // 1: draft-only assistant
        self::assertSame('draft', $versions[1]->release_state);
        self::assertSame('draft', $versions[1]->release_stage);
        self::assertNull($versions[1]->published_at);
        self::assertNull($versions[1]->release_note); // empty string -> NULL
        self::assertSame(0, (int) $versions[1]->version);

        // 2: private assistant with denied review
        self::assertSame('release', $versions[2]->release_state);
        self::assertSame('private', $versions[2]->release_stage);
        self::assertNull($versions[2]->published_at);
        self::assertSame('v1 note', $versions[2]->release_note);

        // 3: organizational assistant with approved review
        self::assertSame('release', $versions[3]->release_state);
        self::assertSame('organizational', $versions[3]->release_stage);
        self::assertSame('2026-11-01 12:00:00', $versions[3]->published_at);
        self::assertSame('v2 note', $versions[3]->release_note);

        // 4: federated assistant with pending review (note salvaged from version 0.0)
        self::assertSame('release', $versions[4]->release_state);
        self::assertSame('federated', $versions[4]->release_stage);
        self::assertSame('pending draft note', $versions[4]->release_note);

        // Review-count guarantee: all 4 reviews migrated, each linked to its assistant's content row.
        $reviews = DB::table('assistant_reviews')->orderBy('assistant_id')->get()->keyBy('assistant_id');
        self::assertCount(4, $reviews);
        self::assertSame('denied', $reviews[1]->status); // needs_revision -> denied
        self::assertSame('Fix prompt', $reviews[1]->message);
        self::assertSame($versions[1]->id, $reviews[1]->assistant_version_id);

        self::assertSame('denied', $reviews[2]->status);
        self::assertSame('Not ready', $reviews[2]->message);
        self::assertSame($versions[2]->id, $reviews[2]->assistant_version_id);

        self::assertSame('approved', $reviews[3]->status);
        self::assertSame($versions[3]->id, $reviews[3]->assistant_version_id);

        self::assertSame('open', $reviews[4]->status); // pending -> open
        self::assertSame('federated', $reviews[4]->requested_release_stage);
        self::assertSame($versions[4]->id, $reviews[4]->assistant_version_id);

        // Orphans deleted; valid children re-pointed.
        self::assertSame(1, DB::table('assistant_tools')->count());
        self::assertSame($versions[3]->id, DB::table('assistant_tools')->value('assistant_version_id'));

        self::assertSame(1, DB::table('assistant_avatars')->count());
        self::assertSame($versions[3]->id, DB::table('assistant_avatars')->value('assistant_version_id'));

        // Shared tag and shared setting survived across two assistants.
        self::assertSame(2, DB::table('assistant_tag')->count());
        self::assertSame(2, DB::table('assistant_setting_values')->count());

        // Attachment re-pointed and all 7 rag_* columns reset to NULL.
        $attachment = DB::table('assistant_attachments')->first();
        self::assertNotNull($attachment);
        self::assertSame($versions[3]->id, $attachment->assistant_version_id);
        self::assertNull($attachment->rag_status);
        self::assertNull($attachment->rag_task_id);
        self::assertNull($attachment->rag_document_id);
        self::assertNull($attachment->rag_batch_id);
        self::assertNull($attachment->rag_error);
        self::assertNull($attachment->rag_user_error);
        self::assertNull($attachment->rag_ingested_at);

        // Identity-level share links untouched.
        self::assertSame(1, DB::table('assistant_share_links')->where('assistant_id', 3)->count());

        // Chats keep resolving: every released assistant is still found by its
        // unchanged handle and resolves to a release row carrying its content.
        $repository = app(AssistantRepository::class);
        foreach (['priv-b' => 'private', 'org-c' => 'organizational', 'fed-d' => 'federated'] as $handle => $stage) {
            $identity = $repository->findOneByHandle($handle);
            self::assertNotNull($identity, $handle);

            $release = $repository->releaseRow($identity->id);
            self::assertNotNull($release, $handle);
            self::assertSame($stage, $release->release_stage->value);
            self::assertSame('Prompt of ' . $handle, $release->system_prompt);
        }

        // Default categories and settings present.
        self::assertGreaterThanOrEqual(8, DB::table('assistant_categories')->count());
        self::assertGreaterThanOrEqual(3, DB::table('assistant_settings')->count());

        // Second up() is a full no-op.
        $migration->up();
        self::assertCount(4, DB::table('assistant_versions')->get());
        self::assertCount(4, DB::table('assistant_reviews')->get());
    }

    public function testSchemaEquivalenceWithFreshInstall(): void
    {
        // Capture fresh-install schema.
        $this->buildBaseSupportTables();
        (require database_path('migrations/2026_08_28_000001_create_assistants.php'))->up();
        $freshSnapshot = $this->snapshotSchema(self::TOUCHED_TABLES);

        // Reset SQLite database and run deployed-shape + transform.
        $this->dropAllTables();
        $this->buildDeployedProdSchema();
        $this->seedDeployedProdData();
        $this->transform()->up();
        $migratedSnapshot = $this->snapshotSchema(self::TOUCHED_TABLES);

        foreach (self::TOUCHED_TABLES as $table) {
            self::assertSame(
                $freshSnapshot[$table]['columns'],
                $migratedSnapshot[$table]['columns'],
                "Column mismatch on table {$table}",
            );
            self::assertSame(
                $freshSnapshot[$table]['uniques'],
                $migratedSnapshot[$table]['uniques'],
                "Unique index mismatch on table {$table}",
            );
        }
    }

    public function testCatchUpKeepsCapabilitiesAndReadsABlankWorkingNoteAsNoNote(): void
    {
        $this->buildDeployedProdSchema();
        $this->seedDeployedProdData();

        // A later deployed release added the capabilities column.
        Schema::table('assistants', static function (Blueprint $table): void {
            $table->json('capabilities')->nullable();
        });
        DB::table('assistants')->where('id', 3)->update(['capabilities' => '["capability:search:auto"]']);

        // The pending submission's working note is blank: no note, although an older version carries one.
        DB::table('assistant_versions')->where('assistant_id', 4)->where('version', 0.0)->update(['text' => '']);

        $this->transform()->up();

        $versions = DB::table('assistant_versions')->orderBy('assistant_id')->get()->keyBy('assistant_id');

        self::assertSame('["capability:search:auto"]', $versions[3]->capabilities);
        self::assertNull($versions[4]->release_note);
        self::assertNull($versions[2]->capabilities);
    }

    public function testResumesAfterStep1WithEmptyBackup(): void
    {
        $this->buildDeployedProdSchema();
        $this->seedDeployedProdData();

        // Simulate interrupted step 1: empty backup tables exist while live tables still have old shape.
        DB::statement('CREATE TABLE _assistants_migration_backup AS SELECT * FROM assistants WHERE 1 = 0');
        DB::statement('CREATE TABLE _assistant_reviews_migration_backup AS SELECT * FROM assistant_reviews WHERE 1 = 0');
        DB::statement('CREATE TABLE _assistant_versions_migration_backup AS SELECT * FROM assistant_versions WHERE 1 = 0');

        $this->transform()->up();

        self::assertSame(4, DB::table('assistant_versions')->count());
        self::assertSame(4, DB::table('assistant_reviews')->count());
        self::assertFalse(Schema::hasTable('_assistants_migration_backup'));
    }

    public function testResumesAfterStep2RecreateBeforeFill(): void
    {
        $this->buildDeployedProdSchema();
        $this->seedDeployedProdData();

        DB::statement('CREATE TABLE _assistants_migration_backup AS SELECT * FROM assistants');
        DB::statement('CREATE TABLE _assistant_reviews_migration_backup AS SELECT * FROM assistant_reviews');
        DB::statement('CREATE TABLE _assistant_versions_migration_backup AS SELECT * FROM assistant_versions');

        // Recreate assistant_versions in new shape, leaving it empty.
        Schema::drop('assistant_versions');
        Schema::create('assistant_versions', static function (Blueprint $table): void {
            $table->id();
            $table->foreignId('assistant_id')->constrained('assistants')->cascadeOnDelete();
            $table->string('release_state')->default('draft');
            $table->unsignedInteger('version')->default(0);
            $table->string('name');
            $table->text('system_prompt');
            $table->text('greeting');
            $table->text('description');
            $table->text('detail_description');
            $table->boolean('allow_remix');
            $table->foreignId('category_id')->nullable()->constrained('assistant_categories')->nullOnDelete();
            $table->boolean('allow_model_select');
            $table->text('model');
            $table->integer('max_tokens');
            $table->float('temp');
            $table->float('top_p');
            $table->json('capabilities')->nullable();
            $table->text('warning')->nullable();
            $table->text('release_note')->nullable();
            $table->string('release_stage')->default('draft');
            $table->timestamp('published_at')->nullable();
            $table->timestamps();
            $table->unique(['assistant_id', 'release_state']);
        });

        $this->transform()->up();

        self::assertSame(4, DB::table('assistant_versions')->count());
        self::assertSame(4, DB::table('assistant_reviews')->count());
        self::assertFalse(Schema::hasTable('_assistants_migration_backup'));
    }

    public function testResumesAfterStep4AndMidStep5(): void
    {
        $this->buildDeployedProdSchema();
        $this->seedDeployedProdData();

        // Run full transform once on a fresh setup, then simulate a mid-step-5 state:
        // backup exists, assistants already slimmed, assistant_tag has assistant_version_id added
        // and its assistant_id FK already dropped.
        DB::statement('CREATE TABLE _assistants_migration_backup AS SELECT * FROM assistants');
        DB::statement('CREATE TABLE _assistant_reviews_migration_backup AS SELECT * FROM assistant_reviews');
        DB::statement('CREATE TABLE _assistant_versions_migration_backup AS SELECT * FROM assistant_versions');

        // Drop content columns from assistants (simulating step 4 done).
        Schema::table('assistants', static function (Blueprint $table): void {
            $table->dropForeign(['category_id']);
            $table->dropColumn([
                'name', 'system_prompt', 'greeting', 'description', 'detail_description',
                'allow_remix', 'category_id', 'allow_model_select', 'model', 'max_tokens',
                'temp', 'top_p', 'release_stage', 'requested_release_stage',
            ]);
        });

        // Partially migrate assistant_tag (add nullable assistant_version_id).
        Schema::table('assistant_tag', static function (Blueprint $table): void {
            $table->unsignedBigInteger('assistant_version_id')->nullable();
        });

        $this->transform()->up();

        self::assertSame(4, DB::table('assistant_versions')->count());
        self::assertSame(4, DB::table('assistant_reviews')->count());
        self::assertSame(2, DB::table('assistant_tag')->count());
        self::assertSame(0, DB::table('assistant_tag')->whereNull('assistant_version_id')->count());
        self::assertFalse(Schema::hasTable('_assistants_migration_backup'));
    }

    private function buildBaseSupportTables(): void
    {
        Schema::create('users', static function (Blueprint $table): void {
            $table->id();
            $table->string('name')->default('User');
            $table->timestamps();
        });

        Schema::create('ai_tools', static function (Blueprint $table): void {
            $table->id();
            $table->string('name')->default('tool');
            $table->timestamps();
        });

        Schema::create('ai_convs', static function (Blueprint $table): void {
            $table->id();
            $table->timestamps();
        });
    }

    private function buildDeployedProdSchema(): void
    {
        $this->buildBaseSupportTables();

        Schema::create('assistant_categories', static function (Blueprint $table): void {
            $table->id();
            $table->string('text')->unique();
            $table->timestamps();
        });

        // Deployed lernki/prod assistants table (no capabilities column).
        Schema::create('assistants', static function (Blueprint $table): void {
            $table->id();
            $table->timestamps();
            $table->string('name');
            $table->string('handle')->unique()->nullable();
            $table->text('system_prompt');
            $table->text('greeting');
            $table->text('description');
            $table->text('detail_description');
            $table->boolean('allow_remix');
            $table->foreignId('category_id')->nullable()->constrained('assistant_categories')->nullOnDelete();
            $table->string('release_stage');
            $table->string('requested_release_stage')->nullable();
            $table->boolean('allow_model_select');
            $table->text('model');
            $table->integer('max_tokens');
            $table->float('temp');
            $table->float('top_p');
            $table->foreignId('creator_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('remixed_creator_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('remixed_assistant_id')->nullable()->constrained('assistants')->nullOnDelete();
        });

        Schema::create('assistant_versions', static function (Blueprint $table): void {
            $table->id();
            $table->decimal('version', 8, 1)->default(1.0);
            $table->foreignId('assistant_id')->constrained('assistants')->cascadeOnDelete();
            $table->text('text');
            $table->json('changed_keys')->nullable();
            $table->json('payload')->nullable();
            $table->timestamps();
            $table->unique(['assistant_id', 'version'], 'assistant_versions_assistant_id_version_unique');
        });

        Schema::create('assistant_tools', static function (Blueprint $table): void {
            $table->id();
            $table->foreignId('assistant_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('ai_tool_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamps();
        });

        Schema::create('assistant_user_prompts', static function (Blueprint $table): void {
            $table->id();
            $table->text('text');
            $table->foreignId('assistant_id')->constrained('assistants')->cascadeOnDelete();
            $table->timestamps();
        });

        Schema::create('assistant_tags', static function (Blueprint $table): void {
            $table->id();
            $table->string('text')->unique();
            $table->timestamps();
        });

        Schema::create('assistant_tag', static function (Blueprint $table): void {
            $table->id();
            $table->foreignId('assistant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('tag_id')->constrained('assistant_tags')->cascadeOnDelete();
            $table->timestamps();
            $table->unique(['assistant_id', 'tag_id']);
        });

        Schema::create('assistant_reviews', static function (Blueprint $table): void {
            $table->id();
            $table->foreignId('assistant_id')->unique()->constrained('assistants')->cascadeOnDelete();
            $table->foreignId('reviewer_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('status')->default('pending');
            $table->text('reason')->nullable();
            $table->timestamp('reviewed_at')->nullable();
            $table->json('history')->nullable();
            $table->timestamps();
        });

        Schema::create('assistant_feedback', static function (Blueprint $table): void {
            $table->id();
            $table->text('text');
            $table->foreignId('assistant_id')->constrained('assistants')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->timestamps();
        });

        Schema::create('assistant_favorite_users', static function (Blueprint $table): void {
            $table->id();
            $table->foreignId('assistant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->timestamps();
            $table->unique(['assistant_id', 'user_id']);
        });

        Schema::create('assistant_settings', static function (Blueprint $table): void {
            $table->id();
            $table->string('key')->unique();
            $table->string('label');
            $table->text('description')->nullable();
            $table->string('ui_type');
            $table->json('ui_options')->nullable();
            $table->text('prompt_template')->nullable();
            $table->json('default_value')->nullable();
            $table->timestamps();
        });

        Schema::create('assistant_setting_values', static function (Blueprint $table): void {
            $table->id();
            $table->foreignId('assistant_id')->constrained('assistants')->cascadeOnDelete();
            $table->foreignId('setting_id')->constrained('assistant_settings')->cascadeOnDelete();
            $table->json('value');
            $table->timestamps();
            $table->unique(['assistant_id', 'setting_id']);
        });

        Schema::create('assistant_avatars', static function (Blueprint $table): void {
            $table->id();
            $table->foreignId('assistant_id')->nullable()->constrained('assistants')->cascadeOnDelete();
            $table->unique('assistant_id');
            $table->string('name');
            $table->string('icon_css', 1000)->default('');
            $table->timestamps();
        });

        Schema::create('assistant_shared_users', static function (Blueprint $table): void {
            $table->id();
            $table->foreignId('assistant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->boolean('can_edit')->default(false);
            $table->timestamps();
            $table->unique(['assistant_id', 'user_id']);
        });

        Schema::create('assistant_share_links', static function (Blueprint $table): void {
            $table->id();
            $table->foreignId('assistant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('token_hash', 64)->unique();
            $table->boolean('can_edit')->default(false);
            $table->timestamp('expires_at')->index();
            $table->timestamps();
        });

        Schema::create('assistant_attachments', static function (Blueprint $table): void {
            $table->id();
            $table->foreignId('assistant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('uuid');
            $table->string('name');
            $table->enum('type', ['image', 'document', 'audio', 'video', 'other']);
            $table->string('mime');
            $table->timestamps();
            $table->string('rag_status')->nullable();
            $table->string('rag_task_id')->nullable();
            $table->text('rag_error')->nullable();
            $table->string('rag_user_error')->nullable();
            $table->timestamp('rag_ingested_at')->nullable();
            $table->string('rag_document_id')->nullable();
            $table->string('rag_batch_id')->nullable();
            $table->index('uuid');
        });
    }

    private function seedDeployedProdData(): void
    {
        $now = '2026-11-01 10:00:00';
        DB::table('users')->insert(['id' => 1, 'name' => 'Author', 'created_at' => $now, 'updated_at' => $now]);
        DB::table('ai_tools')->insert(['id' => 1, 'name' => 'calc', 'created_at' => $now, 'updated_at' => $now]);
        DB::table('assistant_categories')->insert(['id' => 1, 'text' => 'assistants.categories.research', 'created_at' => $now, 'updated_at' => $now]);
        DB::table('assistant_tags')->insert(['id' => 1, 'text' => 'shared-tag', 'created_at' => $now, 'updated_at' => $now]);
        DB::table('assistant_settings')->insert([
            'id' => 1,
            'key' => 'language',
            'label' => 'assistants.settings.language.label',
            'ui_type' => 'select',
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $base = [
            'system_prompt' => 'Prompt',
            'greeting' => 'Hi',
            'description' => 'Desc',
            'detail_description' => 'Detail',
            'allow_remix' => true,
            'category_id' => 1,
            'allow_model_select' => false,
            'model' => 'openai/gpt-4',
            'max_tokens' => 1024,
            'temp' => 0.5,
            'top_p' => 0.9,
            'creator_id' => 1,
            'created_at' => $now,
            'updated_at' => $now,
        ];

        DB::table('assistants')->insert([
            array_merge($base, ['id' => 1, 'name' => 'Draft A', 'handle' => null, 'release_stage' => 'draft', 'requested_release_stage' => null]),
            array_merge($base, ['id' => 2, 'name' => 'Priv B', 'handle' => 'priv-b', 'release_stage' => 'private', 'requested_release_stage' => null, 'system_prompt' => 'Prompt of priv-b']),
            array_merge($base, ['id' => 3, 'name' => 'Org C', 'handle' => 'org-c', 'release_stage' => 'organizational', 'requested_release_stage' => null, 'system_prompt' => 'Prompt of org-c']),
            array_merge($base, ['id' => 4, 'name' => 'Fed D', 'handle' => 'fed-d', 'release_stage' => 'federated', 'requested_release_stage' => 'federated', 'system_prompt' => 'Prompt of fed-d']),
        ]);

        DB::table('assistant_versions')->insert([
            ['assistant_id' => 1, 'version' => 0.0, 'text' => '', 'created_at' => $now, 'updated_at' => $now],
            ['assistant_id' => 2, 'version' => 1.0, 'text' => 'v1 note', 'created_at' => $now, 'updated_at' => $now],
            ['assistant_id' => 3, 'version' => 1.0, 'text' => 'v1 note', 'created_at' => $now, 'updated_at' => $now],
            ['assistant_id' => 3, 'version' => 2.0, 'text' => 'v2 note', 'created_at' => $now, 'updated_at' => $now],
            ['assistant_id' => 4, 'version' => 0.0, 'text' => 'pending draft note', 'created_at' => $now, 'updated_at' => $now],
            ['assistant_id' => 4, 'version' => 1.0, 'text' => 'old note', 'created_at' => $now, 'updated_at' => $now],
        ]);

        DB::table('assistant_reviews')->insert([
            ['assistant_id' => 1, 'reviewer_id' => 1, 'status' => 'needs_revision', 'reason' => 'Fix prompt', 'reviewed_at' => $now, 'created_at' => $now, 'updated_at' => $now],
            ['assistant_id' => 2, 'reviewer_id' => 1, 'status' => 'denied', 'reason' => 'Not ready', 'reviewed_at' => $now, 'created_at' => $now, 'updated_at' => $now],
            ['assistant_id' => 3, 'reviewer_id' => 1, 'status' => 'approved', 'reason' => null, 'reviewed_at' => '2026-11-01 12:00:00', 'created_at' => $now, 'updated_at' => $now],
            ['assistant_id' => 4, 'reviewer_id' => null, 'status' => 'pending', 'reason' => null, 'reviewed_at' => null, 'created_at' => $now, 'updated_at' => $now],
        ]);

        // Orphans + valid rows
        DB::table('assistant_tools')->insert([
            ['assistant_id' => null, 'ai_tool_id' => 1, 'created_at' => $now, 'updated_at' => $now],
            ['assistant_id' => 3, 'ai_tool_id' => 1, 'created_at' => $now, 'updated_at' => $now],
        ]);
        DB::table('assistant_avatars')->insert([
            ['assistant_id' => null, 'name' => '👻', 'icon_css' => '', 'created_at' => $now, 'updated_at' => $now],
            ['assistant_id' => 3, 'name' => '🎓', 'icon_css' => '', 'created_at' => $now, 'updated_at' => $now],
        ]);

        // Shared tag & setting across assistants 2 and 3
        DB::table('assistant_tag')->insert([
            ['assistant_id' => 2, 'tag_id' => 1, 'created_at' => $now, 'updated_at' => $now],
            ['assistant_id' => 3, 'tag_id' => 1, 'created_at' => $now, 'updated_at' => $now],
        ]);
        DB::table('assistant_setting_values')->insert([
            ['assistant_id' => 2, 'setting_id' => 1, 'value' => '"en"', 'created_at' => $now, 'updated_at' => $now],
            ['assistant_id' => 3, 'setting_id' => 1, 'value' => '"de"', 'created_at' => $now, 'updated_at' => $now],
        ]);

        DB::table('assistant_attachments')->insert([
            'assistant_id' => 3,
            'user_id' => 1,
            'uuid' => 'att-uuid-1',
            'name' => 'doc.pdf',
            'type' => 'document',
            'mime' => 'application/pdf',
            'rag_status' => 'ingested',
            'rag_task_id' => 'task-1',
            'rag_document_id' => 'adoc_1',
            'rag_batch_id' => 'batch-1',
            'rag_error' => 'err',
            'rag_user_error' => 'rag.ingestion.err',
            'rag_ingested_at' => $now,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        DB::table('assistant_share_links')->insert([
            'assistant_id' => 3,
            'created_by' => 1,
            'token_hash' => str_repeat('a', 64),
            'can_edit' => false,
            'expires_at' => '2027-01-01 00:00:00',
            'created_at' => $now,
            'updated_at' => $now,
        ]);
    }

    /**
     * @param list<string> $tables
     *
     * @return array<string, array{columns: list<string>, uniques: list<list<string>>}>
     */
    private function snapshotSchema(array $tables): array
    {
        $out = [];
        foreach ($tables as $table) {
            $cols = Schema::getColumnListing($table);
            sort($cols);

            $uniques = [];
            foreach (Schema::getIndexes($table) as $index) {
                if ($index['unique']) {
                    $uniques[] = $index['columns'];
                }
            }
            sort($uniques);

            $out[$table] = ['columns' => $cols, 'uniques' => $uniques];
        }

        return $out;
    }

    /**
     * The transform is a named class in its file — loaded once per process,
     * as the migrator does; requiring it again would redeclare the class.
     */
    private function transform(): MigrateAssistantsToIdentityAndContentRows
    {
        require_once database_path('migrations/2026_12_12_100000_migrate_assistants_to_identity_and_content_rows.php');

        return new MigrateAssistantsToIdentityAndContentRows();
    }

    private function dropAllTables(): void
    {
        Schema::disableForeignKeyConstraints();

        foreach (Schema::getTableListing() as $table) {
            Schema::dropIfExists($table);
        }

        Schema::enableForeignKeyConstraints();
    }
}
