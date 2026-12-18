<?php

declare(strict_types=1);

use App\Services\Assistant\Values\AssistantPromptTemplate;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class() extends Migration {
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

    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('assistant_categories', static function (Blueprint $table): void {
            $table->id();
            $table->string('text')->unique();
            $table->timestamps();
        });

        Schema::create('assistants', static function (Blueprint $table): void {
            $table->id();
            $table->timestamps();

            $table->string('handle')->unique()->nullable();

            $table->foreignId('creator_id')
                ->nullable()
                ->constrained('users')
                ->nullOnDelete();

            $table->foreignId('remixed_creator_id')
                ->nullable()
                ->constrained('users')
                ->nullOnDelete();

            $table->foreignId('remixed_assistant_id')
                ->nullable()
                ->constrained('assistants')
                ->nullOnDelete();
        });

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

            // At most one content row per release_state per assistant.
            $table->unique(['assistant_id', 'release_state']);
        });

        Schema::create('assistant_tools', static function (Blueprint $table): void {
            $table->id();
            $table->foreignId('assistant_version_id')
                ->constrained('assistant_versions')
                ->cascadeOnDelete();
            $table->foreignId('ai_tool_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamps();
        });

        Schema::create('assistant_user_prompts', static function (Blueprint $table): void {
            $table->id();
            $table->text('text');
            $table->foreignId('assistant_version_id')
                ->constrained('assistant_versions')
                ->cascadeOnDelete();
            $table->timestamps();
        });

        Schema::create('assistant_tags', static function (Blueprint $table): void {
            $table->id();
            $table->string('text')->unique();
            $table->timestamps();
        });

        Schema::create('assistant_tag', static function (Blueprint $table): void {
            $table->id();
            $table->foreignId('assistant_version_id')
                ->constrained('assistant_versions')
                ->cascadeOnDelete();
            $table->foreignId('tag_id')
                ->constrained('assistant_tags')
                ->cascadeOnDelete();
            $table->timestamps();

            $table->unique(['assistant_version_id', 'tag_id']);
        });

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

        Schema::create('assistant_feedback', static function (Blueprint $table): void {
            $table->id();
            $table->text('text');
            $table->foreignId('assistant_id')
                ->constrained('assistants')
                ->cascadeOnDelete();
            $table->foreignId('user_id')
                ->constrained('users')
                ->cascadeOnDelete();
            $table->timestamps();
        });

        Schema::create('assistant_favorite_users', static function (Blueprint $table): void {
            $table->id();
            $table->foreignId('assistant_id')
                ->constrained()
                ->cascadeOnDelete();
            $table->foreignId('user_id')
                ->constrained()
                ->cascadeOnDelete();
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
            $table->foreignId('assistant_version_id')
                ->constrained('assistant_versions')
                ->cascadeOnDelete();
            $table->foreignId('setting_id')
                ->constrained('assistant_settings')
                ->cascadeOnDelete();
            $table->json('value');
            $table->timestamps();

            $table->unique(['assistant_version_id', 'setting_id']);
        });

        Schema::create('assistant_avatars', static function (Blueprint $table): void {
            $table->id();
            $table->foreignId('assistant_version_id')
                ->unique()
                ->constrained('assistant_versions')
                ->cascadeOnDelete();
            $table->string('name');
            $table->string('icon_css', 1000)->default('');
            $table->timestamps();
        });

        Schema::create('assistant_shared_users', static function (Blueprint $table): void {
            $table->id();
            $table->foreignId('assistant_id')
                ->constrained()
                ->cascadeOnDelete();
            $table->foreignId('user_id')
                ->constrained()
                ->cascadeOnDelete();
            $table->boolean('can_edit')->default(false);
            $table->timestamps();

            $table->unique(['assistant_id', 'user_id']);
        });

        Schema::create('assistant_share_links', static function (Blueprint $table): void {
            $table->id();
            $table->foreignId('assistant_id')
                ->constrained()
                ->cascadeOnDelete();
            $table->foreignId('created_by')
                ->nullable()
                ->constrained('users')
                ->nullOnDelete();
            $table->string('token_hash', 64)->unique();
            $table->boolean('can_edit')->default(false);
            $table->timestamp('expires_at')->index();
            $table->timestamps();
        });

        Schema::create('assistant_attachments', static function (Blueprint $table): void {
            $table->id();
            $table->foreignId('assistant_version_id')
                ->constrained('assistant_versions')
                ->cascadeOnDelete();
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

        if (Schema::hasTable('ai_convs') && !Schema::hasColumn('ai_convs', 'assistant_handle')) {
            Schema::table('ai_convs', static function (Blueprint $table): void {
                $table->string('assistant_handle')->nullable()->index();
            });
        }

        $this->seedDefaults();
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        if (Schema::hasTable('ai_convs') && Schema::hasColumn('ai_convs', 'assistant_handle')) {
            Schema::table('ai_convs', static function (Blueprint $table): void {
                $table->dropColumn('assistant_handle');
            });
        }

        Schema::dropIfExists('assistant_attachments');
        Schema::dropIfExists('assistant_share_links');
        Schema::dropIfExists('assistant_shared_users');
        Schema::dropIfExists('assistant_avatars');
        Schema::dropIfExists('assistant_setting_values');
        Schema::dropIfExists('assistant_settings');
        Schema::dropIfExists('assistant_favorite_users');
        Schema::dropIfExists('assistant_feedback');
        Schema::dropIfExists('assistant_review_flag_comments');
        Schema::dropIfExists('assistant_review_flags');
        Schema::dropIfExists('assistant_submission_blocks');
        Schema::dropIfExists('assistant_reviews');
        Schema::dropIfExists('assistant_tag');
        Schema::dropIfExists('assistant_tags');
        Schema::dropIfExists('assistant_user_prompts');
        Schema::dropIfExists('assistant_tools');
        Schema::dropIfExists('assistant_versions');
        Schema::dropIfExists('assistants');
        Schema::dropIfExists('assistant_categories');
    }

    private function seedDefaults(): void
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
};
