<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Allows the same `model_id` to be offered by several providers (e.g. `gemma-4-31b-it` on GWDG and Google).
 *
 * `ai_models.model_id` becomes unique per provider instead of globally. `system_models` can therefore no
 * longer reference a model by `model_id`, so it gets an `ai_model_id` foreign key to the numeric id.
 * `system_models.model_id` is dropped by the next migration, which also converts the stored model references.
 *
 * Both changes are now done before the first config sync that needs them, by 2026_03_02_180835 and
 * 2026_04_22_130004. This migration stays as a safety net for installations where those could not do the
 * work, and is a no-op wherever it is already done.
 */
return new class extends Migration {
    public function up(): void
    {
        if (!Schema::hasColumn('system_models', 'ai_model_id')) {
            Schema::table('system_models', function (Blueprint $table) {
                $table->foreignId('ai_model_id')->nullable()->after('usage_type')
                    ->constrained('ai_models')->restrictOnDelete();
            });
        }

        if (Schema::hasColumn('system_models', 'model_id')) {
            // Only rows that are not linked yet: on fresh installs the config sync already wrote ai_model_id.
            // The same model_id may exist for several providers: the model created first wins.
            DB::table('system_models')
                ->whereNull('ai_model_id')
                ->update([
                    'ai_model_id' => DB::raw('(SELECT ai_models.id FROM ai_models WHERE ai_models.model_id = system_models.model_id ORDER BY ai_models.id LIMIT 1)'),
                ]);

            if (Schema::hasForeignKey('system_models', ['model_id'])) {
                Schema::table('system_models', function (Blueprint $table) {
                    $table->dropForeign(['model_id']);
                });
            }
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
        if (Schema::hasIndex('ai_models', 'ai_models_provider_id_model_id_unique')) {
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

        if (Schema::hasColumn('system_models', 'ai_model_id')) {
            Schema::table('system_models', function (Blueprint $table) {
                if (Schema::hasColumn('system_models', 'model_id') && !Schema::hasForeignKey('system_models', ['model_id'])) {
                    $table->foreign('model_id')->references('model_id')->on('ai_models')->restrictOnDelete();
                }
                $table->dropConstrainedForeignId('ai_model_id');
            });
        }
    }
};
