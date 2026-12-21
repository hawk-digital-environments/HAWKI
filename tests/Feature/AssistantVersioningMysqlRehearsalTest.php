<?php

declare(strict_types=1);

namespace Tests\Feature;

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use MigrateAssistantsToIdentityAndContentRows;
use PDO;
use PDOException;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Tests\TestCase;

/**
 * The identity/content transform on MySQL — the database the deployed
 * installs run on. AssistantVersioningMigrationTest proves the mapping on
 * SQLite; it cannot show MySQL DDL behaviour (`CREATE TABLE … LIKE`
 * backups, foreign-key and index drop ordering, column changes), which only
 * this rehearsal covers.
 *
 * Opt-in: the `mysql-rehearsal` group is excluded in phpunit.xml, so the
 * regular suites never touch a MySQL server. Run it by hand; it works on
 * scratch databases it creates and drops itself:
 *
 *     docker exec hawki-app vendor/bin/phpunit --group mysql-rehearsal --no-coverage
 *
 * It connects to DB_HOST/DB_PORT as root with DB_ROOT_PASSWORD — the
 * application's own account is limited to its database — unless
 * ASSISTANT_REHEARSAL_DB_USERNAME / ASSISTANT_REHEARSAL_DB_PASSWORD say
 * otherwise.
 *
 * To rehearse against a restored copy of the evaluation-server dump instead,
 * name that database — it is transformed in place and never dropped; its name
 * must contain "rehearsal":
 *
 *     docker exec -e ASSISTANT_REHEARSAL_DB=lernki_rehearsal hawki-app \
 *         vendor/bin/phpunit --group mysql-rehearsal --no-coverage
 */
#[CoversNothing]
#[Group('mysql-rehearsal')]
class AssistantVersioningMysqlRehearsalTest extends TestCase
{
    private const string CONNECTION = 'assistant-migration-rehearsal';

    /** Database names may hold 64 characters; the suffixes below stay well inside that. */
    private const string SCRATCH_PREFIX = 'hawki_rehearsal_';

    private const string TRANSFORM_MIGRATION = 'migrations/2026_12_12_100000_migrate_assistants_to_identity_and_content_rows.php';

    private const string ORGANIZATIONS_MIGRATION = 'migrations/2026_08_28_000002_create_organizations_table.php';

    private const array TOUCHED_TABLES = [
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

    private const array CHILD_TABLES = [
        'assistant_attachments',
        'assistant_tools',
        'assistant_tag',
        'assistant_setting_values',
        'assistant_avatars',
        'assistant_user_prompts',
    ];

    private const array INGESTION_COLUMNS = [
        'rag_status',
        'rag_task_id',
        'rag_document_id',
        'rag_batch_id',
        'rag_error',
        'rag_user_error',
        'rag_ingested_at',
    ];

    private const array BACKUP_SOURCES = [
        '_assistants_migration_backup' => 'assistants',
        '_assistant_reviews_migration_backup' => 'assistant_reviews',
        '_assistant_versions_migration_backup' => 'assistant_versions',
    ];

    /** Scratch database name suffixes of the resume scenarios. @var array<string, string> */
    private const array SCRATCH_SUFFIXES = [
        'emptyBackups' => 'empty_backups',
        'recreatedBeforeFill' => 'recreated',
        'tagForeignKeyDropped' => 'tag_fk',
        'notNullWithoutForeignKey' => 'not_null_no_fk',
    ];

    private string|null $defaultConnection = null;

    /** @var list<string> */
    private array $scratchDatabases = [];

    protected function setUp(): void
    {
        parent::setUp();

        if (!\extension_loaded('pdo_mysql')) {
            $this->markTestSkipped('The rehearsal needs pdo_mysql.');
        }

        $this->defaultConnection = (string) config('database.default');
    }

    protected function tearDown(): void
    {
        try {
            $this->useConnection(null);

            foreach ($this->scratchDatabases as $database) {
                $this->adminPdo()->exec("DROP DATABASE IF EXISTS `{$database}`");
            }
        } finally {
            parent::tearDown();
        }
    }

    public function testItTransformsTheDeployedShapeOnMysql(): void
    {
        $deployed = $this->useFreshScratchDatabase('deployed');
        $this->buildDeployedProdSchema();
        $this->seedDeployedProdData();

        $this->transform()->up();

        $this->assertDeployedMapping();
        $this->assertSchemaMatchesAFreshInstall($deployed);
        $this->assertSecondRunIsANoop();
    }

    /** @return iterable<string, array{string}> */
    public static function provideTestItResumesOnMysqlFromHandMadeIntermediateStatesData(): iterable
    {
        yield 'after step 1, empty backups' => ['emptyBackups'];

        yield 'after step 2, recreated but not filled' => ['recreatedBeforeFill'];

        yield 'mid-step 5, the tag foreign key is gone' => ['tagForeignKeyDropped'];

        yield 'mid-step 5, attachments are not-null without their foreign key' => ['notNullWithoutForeignKey'];
    }

    #[DataProvider('provideTestItResumesOnMysqlFromHandMadeIntermediateStatesData')]
    public function testItResumesOnMysqlFromHandMadeIntermediateStates(string $scenario): void
    {
        $this->useFreshScratchDatabase('resume_' . self::SCRATCH_SUFFIXES[$scenario]);
        $this->buildDeployedProdSchema();
        $this->seedDeployedProdData();

        match ($scenario) {
            'emptyBackups' => $this->interruptAfterStep1(),
            'recreatedBeforeFill' => $this->interruptAfterStep2Recreate(),
            'tagForeignKeyDropped' => $this->interruptInStep5AfterTheTagForeignKeyDrop(),
            'notNullWithoutForeignKey' => $this->interruptInStep5AfterTheNotNullChange(),
            default => static::fail("Unknown scenario {$scenario}."),
        };

        $this->transform()->up();

        static::assertSame(4, DB::table('assistant_versions')->count());
        static::assertSame(4, DB::table('assistant_reviews')->count());
        static::assertSame(2, DB::table('assistant_tag')->count());
        static::assertSame(0, DB::table('assistant_tag')->whereNull('assistant_version_id')->count());
        static::assertTrue($this->hasForeignKey('assistant_attachments', 'assistant_version_id'));
        $this->assertBackupsAreGone();
    }

    public function testItTransformsARestoredDumpCopy(): void
    {
        $database = getenv('ASSISTANT_REHEARSAL_DB');

        if (!\is_string($database) || '' === trim($database)) {
            $this->markTestSkipped('Set ASSISTANT_REHEARSAL_DB to the restored dump copy (its name must contain "rehearsal").');
        }

        $database = trim($database);
        static::assertMatchesRegularExpression('/rehearsal/i', $database, 'Refusing to transform a database whose name does not mark it as a rehearsal copy.');

        $this->useConnection($database);
        static::assertTrue(
            Schema::hasColumn('assistants', 'release_stage') || Schema::hasTable((string) array_key_first(self::BACKUP_SOURCES)),
            'Nothing to transform: the database is neither in the deployed shape nor an interrupted run.',
        );

        $before = $this->countRows();
        $orphans = $this->countOrphans();

        $this->transform()->up();

        $after = $this->countRows();

        static::assertSame($before['assistants'], $after['assistant_versions'], 'Exactly one content row per assistant.');
        static::assertSame($before['assistants'], DB::table('assistant_versions')->distinct()->count('assistant_id'), 'Exactly one content row per assistant.');
        static::assertSame($before['assistant_reviews'], $after['assistant_reviews'], 'Every review survived.');

        foreach (self::CHILD_TABLES as $table) {
            static::assertSame($before[$table] - $orphans[$table], $after[$table], "Row count of {$table}.");
            static::assertSame(0, DB::table($table)->whereNull('assistant_version_id')->count(), "Children of {$table} without a content row.");
        }

        $ingested = DB::table('assistant_attachments');

        foreach (self::INGESTION_COLUMNS as $column) {
            $ingested->orWhereNotNull($column);
        }

        static::assertSame(0, $ingested->count(), 'Ingestion state left behind on attachments.');
        $this->assertBackupsAreGone();
        $this->assertSchemaMatchesAFreshInstall($database);
        $this->assertSecondRunIsANoop();
    }

    // =========================================================================
    // Interrupted runs, built by hand
    // =========================================================================

    /** Step 1 died after creating the backups, before filling them. */
    private function interruptAfterStep1(): void
    {
        foreach (self::BACKUP_SOURCES as $backup => $source) {
            DB::statement("CREATE TABLE `{$backup}` LIKE `{$source}`");
        }
    }

    /** Step 2 died after recreating assistant_versions, before filling it. */
    private function interruptAfterStep2Recreate(): void
    {
        $this->backUpDeployedTables();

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
    }

    /** Step 5 died on assistant_tag after its foreign key went, before the unique and the column. */
    private function interruptInStep5AfterTheTagForeignKeyDrop(): void
    {
        $this->backUpDeployedTables();

        Schema::table('assistant_tag', static function (Blueprint $table): void {
            $table->dropForeign(['assistant_id']);
        });
    }

    /** Step 5 died on assistant_attachments after the not-null change, before its foreign key. */
    private function interruptInStep5AfterTheNotNullChange(): void
    {
        $this->transform()->up();

        foreach (self::BACKUP_SOURCES as $backup => $source) {
            DB::statement("CREATE TABLE `{$backup}` LIKE `{$source}`");
            DB::statement("INSERT INTO `{$backup}` SELECT * FROM `{$source}`");
        }

        Schema::table('assistant_attachments', static function (Blueprint $table): void {
            $table->dropForeign(['assistant_version_id']);
        });
    }

    private function backUpDeployedTables(): void
    {
        foreach (self::BACKUP_SOURCES as $backup => $source) {
            DB::statement("CREATE TABLE `{$backup}` LIKE `{$source}`");
            DB::statement("INSERT INTO `{$backup}` SELECT * FROM `{$source}`");
        }
    }

    // =========================================================================
    // Assertions
    // =========================================================================

    private function assertDeployedMapping(): void
    {
        $versions = DB::table('assistant_versions')->orderBy('assistant_id')->get()->keyBy('assistant_id');
        $reviews = DB::table('assistant_reviews')->orderBy('assistant_id')->get()->keyBy('assistant_id');

        static::assertCount(4, $versions);
        static::assertCount(4, $reviews);

        // 1: draft-only assistant — the blank working note is no note
        static::assertSame(
            ['draft', 'draft', null, null, 0],
            [$versions[1]->release_state, $versions[1]->release_stage, $versions[1]->published_at, $versions[1]->release_note, (int) $versions[1]->version],
        );

        // 2: private assistant with a denied review
        static::assertSame(
            ['release', 'private', null, 'v1 note'],
            [$versions[2]->release_state, $versions[2]->release_stage, $versions[2]->published_at, $versions[2]->release_note],
        );

        // 3: organizational assistant with an approved review
        static::assertSame(
            ['release', 'organizational', '2026-11-01 12:00:00', 'v2 note'],
            [$versions[3]->release_state, $versions[3]->release_stage, $versions[3]->published_at, $versions[3]->release_note],
        );

        // 4: federated assistant with a pending review — its note salvaged from version 0.0
        static::assertSame(
            ['release', 'federated', 'pending draft note'],
            [$versions[4]->release_state, $versions[4]->release_stage, $versions[4]->release_note],
        );

        static::assertSame(['denied', 'Fix prompt'], [$reviews[1]->status, $reviews[1]->message]);
        static::assertSame(['denied', 'Not ready'], [$reviews[2]->status, $reviews[2]->message]);
        static::assertSame('approved', $reviews[3]->status);
        static::assertSame(['open', 'federated'], [$reviews[4]->status, $reviews[4]->requested_release_stage]);

        foreach ($reviews as $assistantId => $review) {
            static::assertSame($versions[$assistantId]->id, $review->assistant_version_id, "Review of assistant {$assistantId} links to its content row.");
        }

        // Orphans deleted; valid children re-pointed
        static::assertSame(1, DB::table('assistant_tools')->count());
        static::assertSame($versions[3]->id, DB::table('assistant_tools')->value('assistant_version_id'));
        static::assertSame(1, DB::table('assistant_avatars')->count());
        static::assertSame($versions[3]->id, DB::table('assistant_avatars')->value('assistant_version_id'));

        // Shared tag and shared setting survived across two assistants
        static::assertSame(2, DB::table('assistant_tag')->count());
        static::assertSame(2, DB::table('assistant_setting_values')->count());

        $attachment = DB::table('assistant_attachments')->first();
        static::assertNotNull($attachment);
        static::assertSame($versions[3]->id, $attachment->assistant_version_id);

        foreach (self::INGESTION_COLUMNS as $column) {
            static::assertNull($attachment->{$column}, "Ingestion column {$column} is not reset.");
        }

        static::assertSame(1, DB::table('assistant_share_links')->where('assistant_id', 3)->count());
        static::assertGreaterThanOrEqual(8, DB::table('assistant_categories')->count());
        static::assertGreaterThanOrEqual(3, DB::table('assistant_settings')->count());
        $this->assertBackupsAreGone();
    }

    private function assertSecondRunIsANoop(): void
    {
        $before = $this->countRows();

        $this->transform()->up();

        static::assertSame($before, $this->countRows());
        $this->assertBackupsAreGone();
    }

    private function assertBackupsAreGone(): void
    {
        foreach (array_keys(self::BACKUP_SOURCES) as $backup) {
            static::assertFalse(Schema::hasTable($backup), "{$backup} is left behind.");
        }
    }

    /** The touched tables of the transformed database must equal a fresh install's. */
    private function assertSchemaMatchesAFreshInstall(string $transformed): void
    {
        $migrated = $this->snapshotSchema(self::TOUCHED_TABLES);
        $fresh = $this->snapshotFreshInstall();
        $this->useConnection($transformed);

        foreach (self::TOUCHED_TABLES as $table) {
            static::assertSame(
                self::describeSchema($fresh[$table]),
                self::describeSchema($migrated[$table]),
                "{$table} differs from a fresh install (fresh install first, transformed second).",
            );
        }
    }

    /**
     * @param array{columns: array<string, array{type: string, nullable: bool, default: string|null}>, uniques: list<string>, foreign_keys: list<string>} $table
     *
     * @return list<string>
     */
    private static function describeSchema(array $table): array
    {
        $lines = [];

        foreach ($table['columns'] as $name => $definition) {
            $lines[] = "column {$name} " . json_encode($definition, JSON_THROW_ON_ERROR);
        }

        foreach ($table['uniques'] as $unique) {
            $lines[] = "unique ({$unique})";
        }

        foreach ($table['foreign_keys'] as $foreignKey) {
            $lines[] = "foreign key {$foreignKey}";
        }

        return $lines;
    }

    /**
     * @param list<string> $tables
     *
     * @return array<string, array{columns: array<string, array{type: string, nullable: bool, default: string|null}>, uniques: list<string>, foreign_keys: list<string>}>
     */
    private function snapshotSchema(array $tables): array
    {
        $snapshot = [];

        foreach ($tables as $table) {
            $columns = [];

            foreach (Schema::getColumns($table) as $column) {
                $columns[(string) $column['name']] = [
                    'type' => strtolower((string) $column['type']),
                    'nullable' => (bool) $column['nullable'],
                    'default' => isset($column['default']) && '' !== $column['default'] ? (string) $column['default'] : null,
                ];
            }

            ksort($columns);

            $uniques = [];
            $foreignKeys = [];

            foreach (Schema::getIndexes($table) as $index) {
                if ($index['unique']) {
                    $uniques[] = implode(',', $index['columns']);
                }
            }

            foreach (Schema::getForeignKeys($table) as $foreignKey) {
                $foreignKeys[] = implode(',', $foreignKey['columns']) . ' -> ' . $foreignKey['foreign_table']
                    . '(' . implode(',', $foreignKey['foreign_columns']) . ') on delete ' . $foreignKey['on_delete'];
            }

            sort($uniques);
            sort($foreignKeys);

            $snapshot[$table] = ['columns' => $columns, 'uniques' => $uniques, 'foreign_keys' => $foreignKeys];
        }

        return $snapshot;
    }

    /**
     * Runs the whole migration chain on a fresh scratch database and returns
     * its schema.
     *
     * @return array<string, array{columns: array<string, array{type: string, nullable: bool, default: string|null}>, uniques: list<string>, foreign_keys: list<string>}>
     */
    private function snapshotFreshInstall(): array
    {
        $this->useFreshScratchDatabase('fresh_' . uniqid());
        $exit = $this->artisan('migrate', ['--force' => true])->run();
        static::assertSame(0, $exit, 'The fresh install did not migrate cleanly.');
        $this->app[Kernel::class]->setArtisan(null);

        return $this->snapshotSchema(self::TOUCHED_TABLES);
    }

    private function hasForeignKey(string $table, string $column): bool
    {
        foreach (Schema::getForeignKeys($table) as $foreignKey) {
            if ([$column] === $foreignKey['columns']) {
                return true;
            }
        }

        return false;
    }

    /** @return array<string, int> */
    private function countRows(): array
    {
        $counts = [
            'assistants' => DB::table('assistants')->count(),
            'assistant_versions' => DB::table('assistant_versions')->count(),
            'assistant_reviews' => DB::table('assistant_reviews')->count(),
        ];

        foreach (self::CHILD_TABLES as $table) {
            $counts[$table] = DB::table($table)->count();
        }

        return $counts;
    }

    /** Child rows without an identity before the transform — they cannot be re-pointed. @return array<string, int> */
    private function countOrphans(): array
    {
        $orphans = [];

        foreach (self::CHILD_TABLES as $table) {
            $orphans[$table] = Schema::hasColumn($table, 'assistant_id')
                ? DB::table($table)->whereNull('assistant_id')->count()
                : 0;
        }

        return $orphans;
    }

    // =========================================================================
    // Databases and connections
    // =========================================================================

    /** Creates an empty scratch database, points the application at it, and returns its name. */
    private function useFreshScratchDatabase(string $suffix): string
    {
        $database = self::SCRATCH_PREFIX . '_' . $suffix;

        $this->adminPdo()->exec("DROP DATABASE IF EXISTS `{$database}`");

        try {
            $this->adminPdo()->exec("CREATE DATABASE `{$database}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
        } catch (PDOException $exception) {
            static::fail("The rehearsal cannot create its scratch database {$database}: {$exception->getMessage()} — it needs an account that may create databases (ASSISTANT_REHEARSAL_DB_USERNAME / ASSISTANT_REHEARSAL_DB_PASSWORD).");
        }

        $this->scratchDatabases[] = $database;
        $this->useConnection($database);

        return $database;
    }

    /** `null` returns to the application's own default connection. */
    private function useConnection(string|null $database): void
    {
        if (null !== $database) {
            config()->set('database.connections.' . self::CONNECTION, [
                'driver' => 'mysql',
                'host' => $this->serverSetting('HOST', 'mysql'),
                'port' => $this->serverSetting('PORT', '3306'),
                'database' => $database,
                'username' => $this->rehearsalUser(),
                'password' => $this->rehearsalPassword(),
                'charset' => 'utf8mb4',
                'collation' => 'utf8mb4_unicode_ci',
                'prefix' => '',
                'strict' => true,
                'engine' => null,
            ]);
        }

        config()->set('database.default', null !== $database ? self::CONNECTION : ($this->defaultConnection ?? 'sqlite'));
        DB::purge(self::CONNECTION);

        // The facade keeps the schema builder of the connection it resolved first.
        Schema::clearResolvedInstance('db.schema');
    }

    private function adminPdo(): PDO
    {
        return new PDO(
            sprintf('mysql:host=%s;port=%s;charset=utf8mb4', $this->serverSetting('HOST', 'mysql'), $this->serverSetting('PORT', '3306')),
            (string) (getenv('ASSISTANT_REHEARSAL_DB_ADMIN_USERNAME') ?: $this->rehearsalUser()),
            (string) (getenv('ASSISTANT_REHEARSAL_DB_ADMIN_PASSWORD') ?: $this->rehearsalPassword()),
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION],
        );
    }

    /** A rehearsal-specific setting, else the application's own MySQL connection setting. */
    private function serverSetting(string $key, string $default): string
    {
        return (string) (getenv('ASSISTANT_REHEARSAL_DB_' . $key) ?: config('database.connections.mysql.' . strtolower($key), $default));
    }

    /** The account the rehearsal connects with; root, because the application's own user is limited to its database. */
    private function rehearsalUser(): string
    {
        return (string) (getenv('ASSISTANT_REHEARSAL_DB_USERNAME') ?: 'root');
    }

    private function rehearsalPassword(): string
    {
        return (string) (getenv('ASSISTANT_REHEARSAL_DB_PASSWORD') ?: getenv('DB_ROOT_PASSWORD') ?: '');
    }

    private function transform(): MigrateAssistantsToIdentityAndContentRows
    {
        require_once database_path(self::TRANSFORM_MIGRATION);

        return new MigrateAssistantsToIdentityAndContentRows();
    }

    // =========================================================================
    // The deployed lernki/prod shape
    // =========================================================================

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

        // The organizations migration ran right after the create migration on
        // the deployed installs; it adds assistants.organization_id.
        (require database_path(self::ORGANIZATIONS_MIGRATION))->up();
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
}
