<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('system_models', function (Blueprint $table) {
            $table->id();
            /* @see WellKnownSystemModelTypes */
            $table->string('model_type');
            $table->string('usage_type');
            $table->string('model_id');
            // Since 2026_03_02_180835 `ai_models.model_id` is only unique per provider, and MySQL 8.4 refuses
            // a foreign key to a non-unique column. The model is referenced by `ai_model_id` from 2026_04_22_130004 on.
            if (Schema::hasIndex('ai_models', 'ai_models_model_id_unique')) {
                $table->foreign('model_id')->references('model_id')->on('ai_models')->restrictOnDelete();
            }
            $table->timestamps();
            $table->unique(['model_type', 'usage_type']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('system_models');
    }
};
