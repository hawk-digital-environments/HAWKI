<?php

declare(strict_types=1);

use App\Services\Assistant\Values\AssistantPromptTemplate;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

return new class() extends Migration {
    private const BACKUP_ASSISTANTS = '_assistants_migration_backup';
    private const BACKUP_REVIEWS = '_assistant_reviews_migration_backup';
    private const BACKUP_VERSIONS = '_assistant_versions_migration_backup';

    private const DEFAULT_CATEGORIES = [
        'assistants.categories.academic_writing',
        'assistants.categories.computer_science',
        'assistants.categories.study_tools',
        'assistants.categories.science',
        'assistants.categories.campus_life',
        'assistants.categories.research',
        'assistants.categories.math',
        'assistants.categories.languages',
    ];

    public function up(): void
    {
        if (!Schema::hasColumn('assistants', 'release_stage')
            && !Schema::hasTable(self::BACKUP_ASSISTANTS)) {
            return;
        }

        // SQLite rebuilds `assistants` when it loses its content columns, and
        // an enforced foreign key would cascade that rebuild's row delete
        // into the freshly filled content rows. MySQL alters in place.
        $sqlite = 'sqlite' === DB::connection()->getDriverName();

        if ($sqlite) {
            Schema::disableForeignKeyConstraints();
        }

        try {
            $this->createOrRefillBackups();
            $this->rebuildAssistantVersions();
            $this->rebuildAssistantReviews();
            $this->slimAssistants();
            $this->repointChildren();
            $this->resetAttachmentRagState();
            $this->createNewTables();
            $this->ensureDefaults();
            $this->assertAndCleanup();
        } finally {
            if ($sqlite) {
                Schema::enableForeignKeyConstraints();
            }
        }
    }

    public function down(): void
    {
        // Forward-only data transform; restore from pre-upgrade DB backup if needed.
    }

    private function createOrRefillBackups(): void
    {
        $sqlite = 'sqlite' === DB::connection()->getDriverName();

        $sources = [
            'assistants' => [
                self::BACKUP_ASSISTANTS,
                static fn (): bool => Schema::hasColumn('assistants', 'release_stage'),
            ],
            'assistant_reviews' => [
                self::BACKUP_REVIEWS,
                static fn (): bool => !Schema::hasColumn('assistant_reviews', 'submitted_at'),
            ],
            'assistant_versions' => [
                self::BACKUP_VERSIONS,
                static fn (): bool => !Schema::hasColumn('assistant_versions', 'release_state'),
            ],
        ];

        foreach ($sources as $src => [$backup, $isOldShape]) {
            if (!Schema::hasTable($backup)) {
                if ($sqlite) {
                    DB::statement("CREATE TABLE {$backup} AS SELECT * FROM {$src}");
                } else {
                    DB::statement("CREATE TABLE {$backup} LIKE {$src}");
                    DB::statement("INSERT INTO {$backup} SELECT * FROM {$src}");
                }
            } elseif ($isOldShape()) {
                DB::statement($sqlite ? "DELETE FROM {$backup}" : "TRUNCATE TABLE {$backup}");
                DB::statement("INSERT INTO {$backup} SELECT * FROM {$src}");
            }
        }
    }

    private function rebuildAssistantVersions(): void
    {
        if (!Schema::hasColumn('assistant_versions', 'release_state')) {
            Schema::dropIfExists('assistant_versions');

            Schema::create('assistant_versions', static function (Blueprint $table): void {
                $table->id();
                $table->foreignId('assistant_id')
                    ->constrained('assistants')
                    ->cascadeOnDelete();
                $table->string('release_state')->default('draft');
                $table->unsignedInteger('version')->default(0);

                $table->string('name');
                $table->text('system_prompt');
                $table->text('greeting');
                $table->text('description');
                $table->text('detail_description');
                $table->boolean('allow_remix');
                $table->foreignId('category_id')
                    ->nullable()
                    ->constrained('assistant_categories')
                    ->nullOnDelete();
                $table->boolean('allow_model_select');
                $table->text('model');
                $table->integer('max_tokens');
                $table->float('temp');
                $table->float('top_p');
                $table->json('capabilities')->nullable()->comment('Selected capability transfer strings (capability:<key>:<native|auto|<tool>>[:<settings>]).');

                $table->text('warning')->nullable();
                $table->text('release_note')->nullable();
                $table->string('release_stage')->default('draft');
                $table->timestamp('published_at')->nullable();
                $table->timestamps();

                $table->unique(['assistant_id', 'release_state']);
            });
        }

        if (Schema::hasColumn('assistant_versions', 'release_state')
            && 0 === DB::table('assistant_versions')->count()
            && DB::table(self::BACKUP_ASSISTANTS)->count() > 0) {
            $capabilitiesExpr = Schema::hasColumn(self::BACKUP_ASSISTANTS, 'capabilities')
                ? 'b.capabilities'
                : 'NULL';

            DB::statement(<<<SQL
                INSERT INTO assistant_versions
                    (assistant_id, release_state, release_stage, version, warning, release_note,
                     published_at, name, system_prompt, greeting, description, detail_description,
                     allow_remix, category_id, allow_model_select, model, max_tokens, temp, top_p,
                     capabilities, created_at, updated_at)
                SELECT b.id,
                       CASE WHEN b.release_stage IN ('private', 'organizational', 'federated')
                            THEN 'release' ELSE 'draft' END,
                       CASE WHEN b.release_stage IN ('private', 'organizational', 'federated')
                            THEN b.release_stage ELSE 'draft' END,
                       0,
                       NULL,
                       CASE WHEN EXISTS (
                                SELECT 1 FROM _assistant_reviews_migration_backup r
                                WHERE r.assistant_id = b.id AND r.status = 'pending'
                            )
                            THEN (
                                SELECT NULLIF(v.text, '') FROM _assistant_versions_migration_backup v
                                WHERE v.assistant_id = b.id AND v.version = 0
                                LIMIT 1
                            )
                            ELSE (
                                SELECT NULLIF(v.text, '') FROM _assistant_versions_migration_backup v
                                WHERE v.assistant_id = b.id
                                ORDER BY v.version DESC
                                LIMIT 1
                            ) END,
                       CASE WHEN b.release_stage IN ('private', 'organizational', 'federated')
                            THEN (
                                SELECT r.reviewed_at FROM _assistant_reviews_migration_backup r
                                WHERE r.assistant_id = b.id AND r.status = 'approved'
                                LIMIT 1
                            )
                            ELSE NULL END,
                       b.name, b.system_prompt, b.greeting, b.description, b.detail_description,
                       b.allow_remix, b.category_id, b.allow_model_select, b.model,
                       b.max_tokens, b.temp, b.top_p,
                       {$capabilitiesExpr},
                       b.created_at, b.updated_at
                FROM _assistants_migration_backup b
                SQL);
        }
    }

    private function rebuildAssistantReviews(): void
    {
        if (!Schema::hasColumn('assistant_reviews', 'submitted_at')) {
            Schema::dropIfExists('assistant_reviews');

            Schema::create('assistant_reviews', static function (Blueprint $table): void {
                $table->id();
                $table->foreignId('assistant_id')
                    ->constrained('assistants')
                    ->cascadeOnDelete();
                $table->foreignId('assistant_version_id')
                    ->nullable()
                    ->constrained('assistant_versions')
                    ->nullOnDelete();
                $table->foreignId('reviewer_id')
                    ->nullable()
                    ->constrained('users')
                    ->nullOnDelete();
                $table->string('status')->default('open');
                $table->string('requested_release_stage')->nullable();
                $table->text('message')->nullable();
                $table->timestamp('submitted_at')->nullable();
                $table->timestamp('reviewed_at')->nullable();
                $table->timestamps();

                $table->index(['assistant_id']);
            });
        }

        if (Schema::hasColumn('assistant_reviews', 'submitted_at')
            && 0 === DB::table('assistant_reviews')->count()
            && DB::table(self::BACKUP_REVIEWS)->count() > 0) {
            DB::statement(<<<'SQL'
                INSERT INTO assistant_reviews
                    (assistant_id, assistant_version_id, reviewer_id, status,
                     requested_release_stage, message, submitted_at, reviewed_at,
                     created_at, updated_at)
                SELECT r.assistant_id,
                       (SELECT av.id FROM assistant_versions av
                        WHERE av.assistant_id = r.assistant_id
                        LIMIT 1),
                       r.reviewer_id,
                       CASE r.status
                            WHEN 'pending' THEN 'open'
                            WHEN 'approved' THEN 'approved'
                            WHEN 'denied' THEN 'denied'
                            WHEN 'needs_revision' THEN 'denied'
                            ELSE 'denied' END,
                       CASE WHEN r.status = 'pending'
                            THEN (SELECT b.requested_release_stage FROM _assistants_migration_backup b
                                  WHERE b.id = r.assistant_id
                                  LIMIT 1)
                            ELSE NULL END,
                       r.reason,
                       r.created_at,
                       r.reviewed_at,
                       r.created_at,
                       r.updated_at
                FROM _assistant_reviews_migration_backup r
                SQL);
        }
    }

    private function slimAssistants(): void
    {
        $this->dropForeignKeyIfExists('assistants', 'category_id');

        $columnsToDrop = [
            'name',
            'system_prompt',
            'greeting',
            'description',
            'detail_description',
            'allow_remix',
            'category_id',
            'allow_model_select',
            'model',
            'max_tokens',
            'temp',
            'top_p',
            'capabilities',
            'release_stage',
            'requested_release_stage',
        ];

        $existing = array_values(array_filter(
            $columnsToDrop,
            static fn (string $col): bool => Schema::hasColumn('assistants', $col),
        ));

        if ([] !== $existing) {
            Schema::table('assistants', static function (Blueprint $table) use ($existing): void {
                $table->dropColumn($existing);
            });
        }
    }

    private function repointChildren(): void
    {
        $tables = [
            'assistant_attachments' => ['old_unique' => null, 'new_unique' => null, 'has_orphans' => false],
            'assistant_tools' => ['old_unique' => null, 'new_unique' => null, 'has_orphans' => true],
            'assistant_tag' => [
                'old_unique' => ['assistant_id', 'tag_id'],
                'new_unique' => ['assistant_version_id', 'tag_id'],
                'has_orphans' => false,
            ],
            'assistant_setting_values' => [
                'old_unique' => ['assistant_id', 'setting_id'],
                'new_unique' => ['assistant_version_id', 'setting_id'],
                'has_orphans' => false,
            ],
            'assistant_avatars' => [
                'old_unique' => ['assistant_id'],
                'new_unique' => ['assistant_version_id'],
                'has_orphans' => true,
            ],
            'assistant_user_prompts' => ['old_unique' => null, 'new_unique' => null, 'has_orphans' => false],
        ];

        foreach ($tables as $tableName => $config) {
            if ($config['has_orphans'] && Schema::hasColumn($tableName, 'assistant_id')) {
                $deleted = DB::table($tableName)->whereNull('assistant_id')->delete();
                if ($deleted > 0) {
                    Log::info("Assistant migration: deleted {$deleted} orphan row(s) from {$tableName}.");
                }
            }

            if (!Schema::hasColumn($tableName, 'assistant_version_id')) {
                Schema::table($tableName, static function (Blueprint $table): void {
                    $table->unsignedBigInteger('assistant_version_id')->nullable();
                });
            }

            if (Schema::hasColumn($tableName, 'assistant_id')) {
                DB::statement(<<<SQL
                    UPDATE {$tableName}
                    SET assistant_version_id = (
                        SELECT av.id FROM assistant_versions av
                        WHERE av.assistant_id = {$tableName}.assistant_id
                        LIMIT 1
                    )
                    WHERE assistant_version_id IS NULL
                    SQL);
            }

            $this->dropForeignKeyIfExists($tableName, 'assistant_id');

            if (null !== $config['old_unique']) {
                $this->dropUniqueIndexIfExists($tableName, $config['old_unique']);
            }

            if (Schema::hasColumn($tableName, 'assistant_id')) {
                Schema::table($tableName, static function (Blueprint $table): void {
                    $table->dropColumn('assistant_id');
                });
            }

            if (null !== $config['new_unique'] && !$this->hasUniqueIndex($tableName, $config['new_unique'])) {
                Schema::table($tableName, static function (Blueprint $table) use ($config): void {
                    $table->unique($config['new_unique']);
                });
            }

            if ($this->isColumnNullable($tableName, 'assistant_version_id')) {
                Schema::table($tableName, static function (Blueprint $table): void {
                    $table->unsignedBigInteger('assistant_version_id')->nullable(false)->change();
                });
            }

            if (!$this->hasForeignKey($tableName, 'assistant_version_id')) {
                Schema::table($tableName, static function (Blueprint $table): void {
                    $table->foreign('assistant_version_id')
                        ->references('id')
                        ->on('assistant_versions')
                        ->cascadeOnDelete();
                });
            }
        }
    }

    private function resetAttachmentRagState(): void
    {
        if (!Schema::hasTable('assistant_attachments')) {
            return;
        }

        DB::table('assistant_attachments')
            ->where(static function ($query): void {
                $query->whereNotNull('rag_status')
                    ->orWhereNotNull('rag_task_id')
                    ->orWhereNotNull('rag_document_id')
                    ->orWhereNotNull('rag_batch_id')
                    ->orWhereNotNull('rag_error')
                    ->orWhereNotNull('rag_user_error')
                    ->orWhereNotNull('rag_ingested_at');
            })
            ->update([
                'rag_status' => null,
                'rag_task_id' => null,
                'rag_document_id' => null,
                'rag_batch_id' => null,
                'rag_error' => null,
                'rag_user_error' => null,
                'rag_ingested_at' => null,
            ]);
    }

    private function createNewTables(): void
    {
        if (!Schema::hasTable('assistant_submission_blocks')) {
            Schema::create('assistant_submission_blocks', static function (Blueprint $table): void {
                $table->id();
                $table->foreignId('user_id')
                    ->unique()
                    ->constrained('users')
                    ->cascadeOnDelete();
                $table->foreignId('blocked_by_user_id')
                    ->nullable()
                    ->constrained('users')
                    ->nullOnDelete();
                $table->text('reason');
                $table->timestamp('lifted_at')->nullable();
                $table->timestamps();
            });
        }

        if (!Schema::hasTable('assistant_review_flags')) {
            Schema::create('assistant_review_flags', static function (Blueprint $table): void {
                $table->id();
                $table->foreignId('assistant_id')
                    ->constrained('assistants')
                    ->cascadeOnDelete();
                $table->foreignId('created_review_id')
                    ->constrained('assistant_reviews')
                    ->cascadeOnDelete();
                $table->foreignId('resolved_review_id')
                    ->nullable()
                    ->constrained('assistant_reviews')
                    ->nullOnDelete();
                $table->string('field');
                $table->text('value_on_create')->nullable();
                $table->text('message');
                $table->timestamps();

                $table->index(['assistant_id', 'resolved_review_id']);
            });
        }

        if (!Schema::hasTable('assistant_review_flag_comments')) {
            Schema::create('assistant_review_flag_comments', static function (Blueprint $table): void {
                $table->id();
                $table->foreignId('flag_id')
                    ->constrained('assistant_review_flags')
                    ->cascadeOnDelete();
                $table->foreignId('user_id')
                    ->constrained('users')
                    ->cascadeOnDelete();
                $table->text('message');
                $table->timestamps();
            });
        }
    }

    private function ensureDefaults(): void
    {
        $now = now();

        DB::table('assistant_categories')->insertOrIgnore(array_map(
            static fn (string $text): array => ['text' => $text, 'created_at' => $now, 'updated_at' => $now],
            self::DEFAULT_CATEGORIES,
        ));

        $settings = [
            'language' => [
                'options' => ['', 'en', 'de'],
                'prompt_template' => AssistantPromptTemplate::LANGUAGE,
            ],
            'formality' => [
                'options' => ['', 'casual', 'balanced', 'professional', 'academic'],
                'prompt_template' => AssistantPromptTemplate::FORMALITY,
            ],
            'answer_style' => [
                'options' => ['', 'concise', 'balanced', 'detailed'],
                'prompt_template' => AssistantPromptTemplate::ANSWER_STYLE,
            ],
        ];

        foreach ($settings as $key => $setting) {
            DB::table('assistant_settings')->updateOrInsert(
                ['key' => $key],
                [
                    'label' => "assistants.settings.{$key}.label",
                    'description' => "assistants.settings.{$key}.description",
                    'ui_type' => 'select',
                    'ui_options' => json_encode(array_map(
                        static fn (string $value): array => [
                            'value' => $value,
                            'label' => "assistants.settings.{$key}.options." . ('' === $value ? 'not_set' : $value),
                        ],
                        $setting['options'],
                    )),
                    'prompt_template' => $setting['prompt_template'],
                    'default_value' => json_encode(''),
                    'created_at' => $now,
                    'updated_at' => $now,
                ],
            );
        }
    }

    private function assertAndCleanup(): void
    {
        $backupAssistants = DB::table(self::BACKUP_ASSISTANTS)->count();
        $versions = DB::table('assistant_versions')->count();
        if ($versions !== $backupAssistants) {
            throw new \RuntimeException(
                "Assistant migration count mismatch: assistant_versions ({$versions}) !== " . self::BACKUP_ASSISTANTS . " ({$backupAssistants}). Backup tables kept for diagnosis: "
                . implode(', ', [self::BACKUP_ASSISTANTS, self::BACKUP_REVIEWS, self::BACKUP_VERSIONS]),
            );
        }

        $backupReviews = DB::table(self::BACKUP_REVIEWS)->count();
        $reviews = DB::table('assistant_reviews')->count();
        if ($reviews !== $backupReviews) {
            throw new \RuntimeException(
                "Assistant migration count mismatch: assistant_reviews ({$reviews}) !== " . self::BACKUP_REVIEWS . " ({$backupReviews}). Backup tables kept for diagnosis: "
                . implode(', ', [self::BACKUP_ASSISTANTS, self::BACKUP_REVIEWS, self::BACKUP_VERSIONS]),
            );
        }

        $childTables = [
            'assistant_attachments',
            'assistant_tools',
            'assistant_tag',
            'assistant_setting_values',
            'assistant_avatars',
            'assistant_user_prompts',
        ];
        foreach ($childTables as $tableName) {
            $nulls = DB::table($tableName)->whereNull('assistant_version_id')->count();
            if ($nulls > 0) {
                throw new \RuntimeException(
                    "Assistant migration found {$nulls} null assistant_version_id row(s) in {$tableName}. Backup tables kept for diagnosis: "
                    . implode(', ', [self::BACKUP_ASSISTANTS, self::BACKUP_REVIEWS, self::BACKUP_VERSIONS]),
                );
            }
        }

        Schema::dropIfExists(self::BACKUP_VERSIONS);
        Schema::dropIfExists(self::BACKUP_REVIEWS);
        Schema::dropIfExists(self::BACKUP_ASSISTANTS);
    }

    private function hasForeignKey(string $tableName, string $column): bool
    {
        foreach (Schema::getForeignKeys($tableName) as $fk) {
            if ($fk['columns'] === [$column]) {
                return true;
            }
        }

        return false;
    }

    private function dropForeignKeyIfExists(string $tableName, string $column): void
    {
        if ($this->hasForeignKey($tableName, $column)) {
            Schema::table($tableName, static function (Blueprint $table) use ($column): void {
                $table->dropForeign([$column]);
            });
        }
    }

    /**
     * @param list<string> $columns
     */
    private function hasUniqueIndex(string $tableName, array $columns): bool
    {
        foreach (Schema::getIndexes($tableName) as $index) {
            if ($index['unique'] && $index['columns'] === $columns) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param list<string> $columns
     */
    private function dropUniqueIndexIfExists(string $tableName, array $columns): void
    {
        foreach (Schema::getIndexes($tableName) as $index) {
            if ($index['unique'] && $index['columns'] === $columns) {
                $indexName = $index['name'];
                Schema::table($tableName, static function (Blueprint $table) use ($indexName): void {
                    $table->dropUnique($indexName);
                });
            }
        }
    }

    private function isColumnNullable(string $tableName, string $column): bool
    {
        foreach (Schema::getColumns($tableName) as $col) {
            if ($col['name'] === $column) {
                return (bool) $col['nullable'];
            }
        }

        return false;
    }
};
