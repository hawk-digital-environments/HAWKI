<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Schema;
use Symfony\Component\Console\Output\ConsoleOutput;

/**
 * Used to re-run the config sync after the schema fix of 2026_10_16_120000. That is no longer needed: the
 * schema is now fixed before the first sync (2026_03_02_180835 and 2026_04_22_130004), so the regular sync
 * migrations complete. This migration only stays in place because it is part of existing migration
 * histories; it just reports if the schema fix is missing.
 */
return new class extends Migration {
    public function up(): void
    {
        if (Schema::hasIndex('ai_models', 'ai_models_provider_id_model_id_unique')
            && Schema::hasColumn('system_models', 'ai_model_id')) {
            return;
        }

        (new ConsoleOutput())->writeln(
            '<comment>Expected ai_models.model_id to be unique per provider and system_models to reference ai_model_id, but the schema differs. The config sync may fail for models offered by several providers.</comment>'
        );
    }

    public function down(): void
    {
    }
};
