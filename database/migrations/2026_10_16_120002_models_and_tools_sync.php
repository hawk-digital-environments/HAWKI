<?php

use App\Services\Ai\ConfigFileSync\ConfigSyncMigrationTrait;
use Illuminate\Database\Migrations\Migration;

/**
 * Syncs the config files again once `ai_models.model_id` is unique per provider and `system_models`
 * references its model by `ai_model_id`. On a fresh install the earlier sync migrations run against the
 * old schema, so a `model_id` offered by several providers (e.g. `gemma-4-31b-it`) and the system models
 * could not be synced before.
 */
return new class extends Migration {
    use ConfigSyncMigrationTrait;

    public function down(): void
    {
    }
};
