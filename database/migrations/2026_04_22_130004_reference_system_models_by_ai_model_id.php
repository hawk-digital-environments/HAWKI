<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * `ai_models.model_id` is only unique per provider (see 2026_03_02_180835), so `system_models` can no longer
 * reference its model by `model_id`. It gets an `ai_model_id` foreign key to the numeric id instead, which is
 * what the config sync ({@see \App\Services\Ai\SystemModels\SystemModelRepository::upsert()}) writes.
 *
 * This has to happen before the next config sync (2026_04_27_231122). The now unused `system_models.model_id`
 * column is made nullable here and dropped by 2026_10_16_120001.
 *
 * Every step is skipped if it was already done, e.g. by 2026_10_16_120000 on installations that migrated
 * before this migration existed.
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

        if (!Schema::hasColumn('system_models', 'model_id')) {
            return;
        }

        // The same model_id may exist for several providers: the model created first wins
        DB::table('system_models')
            ->whereNull('ai_model_id')
            ->update([
                'ai_model_id' => DB::raw('(SELECT ai_models.id FROM ai_models WHERE ai_models.model_id = system_models.model_id ORDER BY ai_models.id LIMIT 1)'),
            ]);

        Schema::table('system_models', function (Blueprint $table) {
            if (Schema::hasForeignKey('system_models', ['model_id'])) {
                $table->dropForeign(['model_id']);
            }
            $table->string('model_id')->nullable()->change();
        });
    }

    public function down(): void
    {
        // Already reverted by 2026_10_16_120000, or the column was dropped by 2026_10_16_120001
        if (!Schema::hasColumn('system_models', 'ai_model_id') || !Schema::hasColumn('system_models', 'model_id')) {
            return;
        }

        DB::table('system_models')
            ->whereNull('model_id')
            ->update([
                'model_id' => DB::raw('(SELECT ai_models.model_id FROM ai_models WHERE ai_models.id = system_models.ai_model_id)'),
            ]);

        Schema::table('system_models', function (Blueprint $table) {
            // Only possible while ai_models.model_id is globally unique, see 2026_04_22_130003
            if (Schema::hasIndex('ai_models', 'ai_models_model_id_unique')) {
                $table->foreign('model_id')->references('model_id')->on('ai_models')->restrictOnDelete();
            }
            $table->dropConstrainedForeignId('ai_model_id');
        });
    }
};
