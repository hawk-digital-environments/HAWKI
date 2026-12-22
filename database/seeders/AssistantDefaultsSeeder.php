<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Services\Assistant\Values\AssistantDefaults;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/**
 * Writes the assistant defaults ({@see AssistantDefaults}): every category
 * that is missing, and the well-known settings with their current definition.
 *
 * The assistants migrations call it, so it addresses the tables directly and
 * stores the settings' `default_value` as the JSON string `""` — the shape
 * the prompt composer reads as "not set".
 */
class AssistantDefaultsSeeder extends Seeder
{
    public function run(): void
    {
        $now = now();

        DB::table('assistant_categories')->insertOrIgnore(array_map(
            static fn (string $text): array => ['text' => $text, 'created_at' => $now, 'updated_at' => $now],
            AssistantDefaults::CATEGORIES,
        ));

        foreach (AssistantDefaults::settings() as $key => $setting) {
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
}
