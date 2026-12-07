<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Re-adds the `capabilities` attribute dropped earlier: per-assistant
 * capability variant selections ("capability:<key>:<native|auto|<tool>>").
 * Assistants still carry concrete tools through the `ai_tools` relationship
 * and the knowledge tool is granted ambiently by the RAG module (see
 * RagKnowledgeAgentTool), but provider-native variants (e.g. Gemini's or
 * OpenAI's built-in web search) have no ai_tools row — the persisted
 * capability selection is the only way an assistant can preconfigure them.
 */
return new class() extends Migration {
    public function up(): void
    {
        Schema::table('assistants', static function (Blueprint $table): void {
            $table->json('capabilities')->nullable()->comment('Selected capability transfer strings (capability:<key>:<native|auto|<tool>>[:<settings>]).');
        });
    }

    public function down(): void
    {
        Schema::table('assistants', static function (Blueprint $table): void {
            $table->dropColumn('capabilities');
        });
    }
};
