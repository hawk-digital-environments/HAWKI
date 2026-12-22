<?php

declare(strict_types=1);

use App\Models\Assistants\AssistantAttachment;
use App\Models\Assistants\AssistantReview;
use App\Models\Assistants\AssistantVersion;
use App\Services\Assistant\Values\AssistantReleaseStage;
use App\Services\Assistant\Values\AssistantReleaseState;
use App\Services\Assistant\Values\AssistantReviewStatus;
use Database\Seeders\AssistantDefaultsSeeder;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * The statuses a review row carried before the transform, and the review
 * status each becomes: a pending submission is an open review; everything a
 * reviewer turned down — `needs_revision` included — is a denial.
 */
enum LegacyAssistantReviewStatus: string
{
    case PENDING = 'pending';
    case APPROVED = 'approved';

    public static function toStatus(?string $legacy): AssistantReviewStatus
    {
        return match ($legacy) {
            self::PENDING->value => AssistantReviewStatus::OPEN,
            self::APPROVED->value => AssistantReviewStatus::APPROVED,
            default => AssistantReviewStatus::DENIED,
        };
    }
}

/**
 * Moves the backed-up legacy rows into the identity/content-row shape.
 *
 * The legacy tables have no models — their columns vary with the deployed
 * release — so they are read through the query builder, in chunks. Every row
 * of the new shape is written through its Eloquent model (neither has an
 * observer). The child rows are only re-pointed while they still carry their
 * legacy `assistant_id`, so that one step stays on the query builder.
 */
final class LegacyAssistantRows
{
    private const int CHUNK_SIZE = 500;

    /** The ingestion state of a knowledge file: wiped, the files are indexed anew. */
    private const array INGESTION_COLUMNS = [
        'rag_status',
        'rag_task_id',
        'rag_document_id',
        'rag_batch_id',
        'rag_error',
        'rag_user_error',
        'rag_ingested_at',
    ];

    public function __construct(
        private readonly string $assistantsBackup,
        private readonly string $reviewsBackup,
        private readonly string $versionsBackup,
    ) {
    }

    public function hasAssistants(): bool
    {
        return DB::table($this->assistantsBackup)->exists();
    }

    public function countAssistants(): int
    {
        return DB::table($this->assistantsBackup)->count();
    }

    public function hasReviews(): bool
    {
        return DB::table($this->reviewsBackup)->exists();
    }

    public function countReviews(): int
    {
        return DB::table($this->reviewsBackup)->count();
    }

    /**
     * One content row per backed-up identity: the released assistant's row
     * is its release, anything else its draft.
     */
    public function createContentRows(): void
    {
        $releaseNotes = $this->releaseNotes();
        $releaseDates = $this->approvedReviewDates();
        $hasCapabilities = Schema::hasColumn($this->assistantsBackup, 'capabilities');

        $this->eachLegacyAssistant(static function (object $legacy) use ($releaseNotes, $releaseDates, $hasCapabilities): void {
            $assistantId = (int) $legacy->id;
            $stage = AssistantReleaseStage::tryFrom((string) $legacy->release_stage) ?? AssistantReleaseStage::DRAFT;
            $isRelease = AssistantReleaseStage::DRAFT !== $stage;

            AssistantVersion::unguarded(static fn (): AssistantVersion => AssistantVersion::query()->create([
                'assistant_id' => $assistantId,
                'release_state' => $isRelease ? AssistantReleaseState::RELEASE : AssistantReleaseState::DRAFT,
                'release_stage' => $stage,
                'version' => 0,
                'name' => $legacy->name,
                'system_prompt' => $legacy->system_prompt,
                'greeting' => $legacy->greeting,
                'description' => $legacy->description,
                'detail_description' => $legacy->detail_description,
                'allow_remix' => $legacy->allow_remix,
                'category_id' => $legacy->category_id,
                'allow_model_select' => $legacy->allow_model_select,
                'model' => $legacy->model,
                'max_tokens' => $legacy->max_tokens,
                'temp' => $legacy->temp,
                'top_p' => $legacy->top_p,
                'capabilities' => $hasCapabilities ? \json_decode((string) $legacy->capabilities, true) : null,
                'release_note' => $releaseNotes[$assistantId] ?? null,
                'published_at' => $isRelease ? ($releaseDates[$assistantId] ?? null) : null,
                'created_at' => $legacy->created_at,
                'updated_at' => $legacy->updated_at,
            ]));
        });
    }

    /**
     * Every backed-up review, attached to its identity's content row.
     */
    public function createReviews(): void
    {
        $contentRowIds = AssistantVersion::query()->pluck('id', 'assistant_id')->all();
        $requestedStages = $this->requestedReleaseStages();

        $this->eachLegacyReview(static function (object $legacy) use ($contentRowIds, $requestedStages): void {
            $assistantId = (int) $legacy->assistant_id;
            $status = LegacyAssistantReviewStatus::toStatus(isset($legacy->status) ? (string) $legacy->status : null);

            AssistantReview::unguarded(static fn (): AssistantReview => AssistantReview::query()->create([
                'assistant_id' => $assistantId,
                'assistant_version_id' => $contentRowIds[$assistantId] ?? null,
                'reviewer_id' => $legacy->reviewer_id ?? null,
                'status' => $status,
                'requested_release_stage' => AssistantReviewStatus::OPEN === $status
                    ? AssistantReleaseStage::tryFrom((string) ($requestedStages[$assistantId] ?? ''))
                    : null,
                'message' => $legacy->reason ?? null,
                'submitted_at' => $legacy->created_at,
                'reviewed_at' => $legacy->reviewed_at ?? null,
                'created_at' => $legacy->created_at,
                'updated_at' => $legacy->updated_at,
            ]));
        });
    }

    /**
     * Deletes the child rows whose identity vanished — there is nothing to
     * re-point them to.
     *
     * @param list<string> $tables
     */
    public function deleteOrphans(array $tables): void
    {
        foreach ($tables as $table) {
            if (!Schema::hasColumn($table, 'assistant_id')) {
                continue;
            }

            $deleted = DB::table($table)->whereNull('assistant_id')->delete();
            if ($deleted > 0) {
                Log::info("Assistant migration: deleted {$deleted} orphan row(s) from {$table}.");
            }
        }
    }

    /**
     * Points every child row from its identity to the identity's content row.
     *
     * @param list<string> $tables
     */
    public function pointChildrenToContentRows(array $tables): void
    {
        $contentRowIds = AssistantVersion::query()->pluck('id', 'assistant_id')->all();

        foreach ($tables as $table) {
            if (!Schema::hasColumn($table, 'assistant_id')) {
                continue;
            }

            foreach ($contentRowIds as $assistantId => $contentRowId) {
                DB::table($table)
                    ->where('assistant_id', $assistantId)
                    ->whereNull('assistant_version_id')
                    ->update(['assistant_version_id' => $contentRowId]);
            }
        }
    }

    public function resetAttachmentIngestion(): void
    {
        if (!Schema::hasTable('assistant_attachments')) {
            return;
        }

        AssistantAttachment::query()
            ->where(static function (Builder $query): void {
                foreach (self::INGESTION_COLUMNS as $column) {
                    $query->orWhereNotNull($column);
                }
            })
            ->update(\array_fill_keys(self::INGESTION_COLUMNS, null));
    }

    /**
     * The child rows per table that ended up without a content row.
     *
     * @param list<string> $tables
     *
     * @return array<string, int>
     */
    public function countChildrenWithoutContentRow(array $tables): array
    {
        $counts = [];

        foreach ($tables as $table) {
            $counts[$table] = DB::table($table)->whereNull('assistant_version_id')->count();
        }

        return $counts;
    }

    /**
     * The release note each content row carries: a pending submission keeps
     * its working note (version 0), everything else its latest version's. A
     * blank text is no note.
     *
     * @return array<int, string|null>
     */
    private function releaseNotes(): array
    {
        $pending = $this->pendingReviewAssistantIds();
        $chosenVersion = [];
        $notes = [];

        $this->eachLegacyVersion(static function (object $row) use ($pending, &$chosenVersion, &$notes): void {
            $assistantId = (int) $row->assistant_id;
            $version = (float) $row->version;

            if (isset($pending[$assistantId])) {
                if (0.0 !== $version || \array_key_exists($assistantId, $chosenVersion)) {
                    return;
                }
            } elseif (\array_key_exists($assistantId, $chosenVersion) && $version <= $chosenVersion[$assistantId]) {
                return;
            }

            $chosenVersion[$assistantId] = $version;
            $notes[$assistantId] = '' === $row->text ? null : $row->text;
        });

        return $notes;
    }

    /**
     * @return array<int, true>
     */
    private function pendingReviewAssistantIds(): array
    {
        $ids = DB::table($this->reviewsBackup)
            ->where('status', LegacyAssistantReviewStatus::PENDING->value)
            ->distinct()
            ->pluck('assistant_id');

        return \array_fill_keys($ids->map(static fn ($id): int => (int) $id)->all(), true);
    }

    /**
     * When each identity's first approved review was decided — the release
     * date of a released assistant.
     *
     * @return array<int, string|null>
     */
    private function approvedReviewDates(): array
    {
        $dates = [];

        DB::table($this->reviewsBackup)
            ->where('status', LegacyAssistantReviewStatus::APPROVED->value)
            ->orderBy('id')
            ->lazy()
            ->each(static function (object $row) use (&$dates): void {
                $assistantId = (int) $row->assistant_id;

                if (!\array_key_exists($assistantId, $dates)) {
                    $dates[$assistantId] = $row->reviewed_at;
                }
            });

        return $dates;
    }

    /**
     * @return array<int, string|null>
     */
    private function requestedReleaseStages(): array
    {
        if (!Schema::hasColumn($this->assistantsBackup, 'requested_release_stage')) {
            return [];
        }

        return DB::table($this->assistantsBackup)->pluck('requested_release_stage', 'id')->all();
    }

    private function eachLegacyAssistant(callable $with): void
    {
        DB::table($this->assistantsBackup)
            ->orderBy('id')
            ->chunkById(self::CHUNK_SIZE, static function ($rows) use ($with): void {
                foreach ($rows as $row) {
                    $with($row);
                }
            });
    }

    private function eachLegacyReview(callable $with): void
    {
        DB::table($this->reviewsBackup)
            ->orderBy('id')
            ->chunkById(self::CHUNK_SIZE, static function ($rows) use ($with): void {
                foreach ($rows as $row) {
                    $with($row);
                }
            });
    }

    private function eachLegacyVersion(callable $with): void
    {
        DB::table($this->versionsBackup)
            ->orderBy('id')
            ->chunkById(self::CHUNK_SIZE, static function ($rows) use ($with): void {
                foreach ($rows as $row) {
                    $with($row);
                }
            });
    }
}

/**
 * Turns every assistant into an identity plus content rows: the content
 * columns leave `assistants`, each identity gets one `assistant_versions`
 * row, and its children point at that row instead of the identity.
 *
 * A named migration class: the migrator loads the file once per process, so
 * the classes above can live here. Raw SQL is confined to the backups, which
 * mirror whatever legacy shape the deployed release left behind.
 */
class MigrateAssistantsToIdentityAndContentRows extends Migration
{
    private const string BACKUP_ASSISTANTS = '_assistants_migration_backup';
    private const string BACKUP_REVIEWS = '_assistant_reviews_migration_backup';
    private const string BACKUP_VERSIONS = '_assistant_versions_migration_backup';

    /**
     * The child tables re-pointed to their identity's content row.
     *
     * @var array<string, array{has_orphans: bool, old_unique: null|list<string>, new_unique: null|list<string>}>
     */
    private const array CHILD_TABLES = [
        'assistant_attachments' => ['has_orphans' => false, 'old_unique' => null, 'new_unique' => null],
        'assistant_tools' => ['has_orphans' => true, 'old_unique' => null, 'new_unique' => null],
        'assistant_tag' => [
            'has_orphans' => false,
            'old_unique' => ['assistant_id', 'tag_id'],
            'new_unique' => ['assistant_version_id', 'tag_id'],
        ],
        'assistant_setting_values' => [
            'has_orphans' => false,
            'old_unique' => ['assistant_id', 'setting_id'],
            'new_unique' => ['assistant_version_id', 'setting_id'],
        ],
        'assistant_avatars' => [
            'has_orphans' => true,
            'old_unique' => ['assistant_id'],
            'new_unique' => ['assistant_version_id'],
        ],
        'assistant_user_prompts' => ['has_orphans' => false, 'old_unique' => null, 'new_unique' => null],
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
        if ($this->isSqlite()) {
            Schema::disableForeignKeyConstraints();
        }

        try {
            $rows = new LegacyAssistantRows(self::BACKUP_ASSISTANTS, self::BACKUP_REVIEWS, self::BACKUP_VERSIONS);

            $this->createOrRefillBackups();
            $this->rebuildAssistantVersions($rows);
            $this->rebuildAssistantReviews($rows);
            $this->slimAssistants();
            $this->repointChildren($rows);
            $rows->resetAttachmentIngestion();
            $this->createNewTables();
            (new AssistantDefaultsSeeder())->run();
            $this->assertAndCleanup($rows);
        } finally {
            if ($this->isSqlite()) {
                Schema::enableForeignKeyConstraints();
            }
        }
    }

    public function down(): void
    {
        // Forward-only data transform; restore from pre-upgrade DB backup if needed.
    }

    /**
     * A snapshot of each legacy table, mirroring its exact columns: there is
     * no builder equivalent to `CREATE TABLE … AS SELECT`.
     */
    private function createOrRefillBackups(): void
    {
        $sqlite = $this->isSqlite();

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

    private function rebuildAssistantVersions(LegacyAssistantRows $rows): void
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

        // A resumed run finds the rebuilt table in place; only an empty one is filled.
        if (0 === AssistantVersion::query()->count() && $rows->hasAssistants()) {
            $rows->createContentRows();
        }
    }

    private function rebuildAssistantReviews(LegacyAssistantRows $rows): void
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

        if (0 === AssistantReview::query()->count() && $rows->hasReviews()) {
            $rows->createReviews();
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

    private function repointChildren(LegacyAssistantRows $rows): void
    {
        $tables = \array_keys(self::CHILD_TABLES);

        $rows->deleteOrphans(\array_keys(\array_filter(self::CHILD_TABLES, static fn (array $config): bool => $config['has_orphans'])));

        foreach ($tables as $tableName) {
            if (!Schema::hasColumn($tableName, 'assistant_version_id')) {
                Schema::table($tableName, static function (Blueprint $table): void {
                    $table->unsignedBigInteger('assistant_version_id')->nullable();
                });
            }
        }

        $rows->pointChildrenToContentRows($tables);

        foreach (self::CHILD_TABLES as $tableName => $config) {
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

    /**
     * Every backed-up row must have arrived; otherwise the backups stay for
     * diagnosis.
     */
    private function assertAndCleanup(LegacyAssistantRows $rows): void
    {
        $backups = implode(', ', [self::BACKUP_ASSISTANTS, self::BACKUP_REVIEWS, self::BACKUP_VERSIONS]);

        $versions = AssistantVersion::query()->count();
        if ($versions !== $rows->countAssistants()) {
            throw new RuntimeException(
                "Assistant migration count mismatch: assistant_versions ({$versions}) !== " . self::BACKUP_ASSISTANTS
                . " ({$rows->countAssistants()}). Backup tables kept for diagnosis: {$backups}",
            );
        }

        $reviews = AssistantReview::query()->count();
        if ($reviews !== $rows->countReviews()) {
            throw new RuntimeException(
                "Assistant migration count mismatch: assistant_reviews ({$reviews}) !== " . self::BACKUP_REVIEWS
                . " ({$rows->countReviews()}). Backup tables kept for diagnosis: {$backups}",
            );
        }

        foreach ($rows->countChildrenWithoutContentRow(\array_keys(self::CHILD_TABLES)) as $tableName => $nulls) {
            if ($nulls > 0) {
                throw new RuntimeException(
                    "Assistant migration found {$nulls} null assistant_version_id row(s) in {$tableName}. Backup tables kept for diagnosis: {$backups}",
                );
            }
        }

        Schema::dropIfExists(self::BACKUP_VERSIONS);
        Schema::dropIfExists(self::BACKUP_REVIEWS);
        Schema::dropIfExists(self::BACKUP_ASSISTANTS);
    }

    private function isSqlite(): bool
    {
        return 'sqlite' === DB::connection()->getDriverName();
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
}
