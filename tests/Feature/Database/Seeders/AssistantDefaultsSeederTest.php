<?php

declare(strict_types=1);

namespace Tests\Feature\Database\Seeders;

use App\Services\Assistant\Values\AssistantDefaults;
use App\Services\Assistant\Values\AssistantPromptTemplate;
use Database\Seeders\AssistantDefaultsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\CoversClass;
use Tests\TestCase;

#[CoversClass(AssistantDefaultsSeeder::class)]
#[CoversClass(AssistantDefaults::class)]
class AssistantDefaultsSeederTest extends TestCase
{
    use RefreshDatabase;

    public function testItWritesEveryDefaultOnceAndRefreshesTheSettingsOnRerun(): void
    {
        // The test base class clears what the migrations seeded.
        self::assertSame(0, DB::table('assistant_categories')->count());

        (new AssistantDefaultsSeeder())->run();
        (new AssistantDefaultsSeeder())->run();

        self::assertSame(
            AssistantDefaults::CATEGORIES,
            DB::table('assistant_categories')->orderBy('id')->pluck('text')->all(),
        );
        self::assertSame(
            array_keys(AssistantDefaults::settings()),
            DB::table('assistant_settings')->orderBy('id')->pluck('key')->all(),
        );

        $language = DB::table('assistant_settings')->where('key', 'language')->first();

        self::assertSame('select', $language->ui_type);
        self::assertSame('assistants.settings.language.label', $language->label);
        self::assertSame(AssistantPromptTemplate::LANGUAGE, $language->prompt_template);
        self::assertSame('""', $language->default_value);
        self::assertSame(
            [
                ['value' => '', 'label' => 'assistants.settings.language.options.not_set'],
                ['value' => 'en', 'label' => 'assistants.settings.language.options.en'],
                ['value' => 'de', 'label' => 'assistants.settings.language.options.de'],
            ],
            json_decode((string) $language->ui_options, true),
        );
    }
}
