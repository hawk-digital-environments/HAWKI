<?php

declare(strict_types=1);

namespace Tests\Feature\Database\Seeders;

use App\Models\Assistants\AssistantCategory;
use Database\Seeders\AssistantSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\CoversClass;
use Tests\TestCase;

#[CoversClass(AssistantSeeder::class)]
class AssistantSeederTest extends TestCase
{
    use RefreshDatabase;

    public function testItSeedsEightLiveAssistantsAndOneDraft(): void
    {
        // Categories normally come from the migration; the test base class
        // clears them so tests build their own.
        AssistantCategory::factory()->create();

        $this->seed(AssistantSeeder::class);

        $releases = DB::table('assistant_versions')->where('release_state', 'release');

        self::assertSame(8, DB::table('assistants')->count());
        self::assertSame(8, $releases->count());
        self::assertSame(6, (clone $releases)->where('release_stage', 'organizational')->count());
        self::assertSame(2, (clone $releases)->where('release_stage', 'federated')->count());
        self::assertSame(0, (clone $releases)->whereNull('published_at')->count());

        // Exactly one draft row: a seeder identity never collides with the
        // factory's default release row.
        $draft = DB::table('assistant_versions')->where('release_state', 'draft');
        self::assertSame(1, $draft->count());
        self::assertNull($draft->value('published_at'));

        self::assertSame(8, DB::table('assistant_avatars')->count());
        self::assertSame(16, DB::table('assistant_user_prompts')->count());
        self::assertGreaterThan(0, DB::table('assistant_tag')->count());
    }
}
