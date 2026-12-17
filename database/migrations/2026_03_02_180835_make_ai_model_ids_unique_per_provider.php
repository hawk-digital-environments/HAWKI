<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Allows the same `model_id` to be offered by several providers (e.g. `gemma-4-31b-it` on GWDG and Google):
 * `ai_models.model_id` becomes unique per provider instead of globally.
 *
 * This has to happen before the first config sync ({@see 2026_03_12_151809_initial_ai_models_sync}), otherwise
 * the sync aborts with a duplicate key error as soon as it inserts the second provider of such a model.
 *
 * Every step is skipped if it was already done, e.g. by {@see 2026_10_16_120000_make_ai_model_ids_unique_per_provider}
 * on installations that migrated before this migration existed.
 * If `system_models` still references `ai_models.model_id` by foreign key, the change is left to
 * 2026_10_16_120000, which runs after 2026_04_22_130004 removed that foreign key: MySQL can not drop
 * a unique index a foreign key depends on.
 */
return new class extends Migration {
    public function up(): void
    {
        if (Schema::hasTable('system_models') && Schema::hasForeignKey('system_models', ['model_id'])) {
            return;
        }

        Schema::table('ai_models', function (Blueprint $table) {
            if (!Schema::hasIndex('ai_models', 'ai_models_provider_id_model_id_unique')) {
                $table->unique(['provider_id', 'model_id']);
            }
            if (!Schema::hasIndex('ai_models', 'ai_models_model_id_index')) {
                $table->index('model_id');
            }
            if (Schema::hasIndex('ai_models', 'ai_models_model_id_unique')) {
                $table->dropUnique(['model_id']);
            }
        });
    }

    public function down(): void
    {
        // While system_models exists, reverting is the job of 2026_10_16_120000, which runs first on rollback.
        // Without this check, rolling back a batch in which this migration was a no-op would revert its work.
        if (Schema::hasTable('system_models')
            || !Schema::hasIndex('ai_models', 'ai_models_provider_id_model_id_unique')) {
            return;
        }

        $duplicates = DB::table('ai_models')
            ->select('model_id')
            ->groupBy('model_id')
            ->havingRaw('COUNT(*) > 1')
            ->pluck('model_id');
        if ($duplicates->isNotEmpty()) {
            throw new RuntimeException(sprintf(
                'Cannot make ai_models.model_id globally unique again, these model ids exist for multiple providers: %s. Remove the duplicates first.',
                $duplicates->implode(', ')
            ));
        }

        Schema::table('ai_models', function (Blueprint $table) {
            // MySQL uses the composite unique for the provider_id foreign key, so it needs its own index first
            if (!Schema::hasIndex('ai_models', 'ai_models_provider_id_index')) {
                $table->index('provider_id');
            }
            $table->dropUnique(['provider_id', 'model_id']);
            if (Schema::hasIndex('ai_models', 'ai_models_model_id_index')) {
                $table->dropIndex(['model_id']);
            }
            $table->unique('model_id');
        });
    }
};
