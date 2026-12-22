<?php

declare(strict_types=1);

namespace Tests\Feature\Api\Assistant;

use App\Models\Assistants\Assistant;
use App\Models\Assistants\AssistantAvatar;
use App\Models\User;
use App\Services\Assistant\Values\AssistantReleaseStage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\CoversNothing;
use Tests\TestCase;

#[CoversNothing()]
class AssistantAvatarTest extends TestCase
{
    use RefreshDatabase;

    public function testAssistantAvatarRelationshipIsNullWhenNone(): void
    {
        $user = User::factory()->create();
        $assistant = Assistant::factory()->create(['creator_id' => $user->id]);
        $version = $assistant->release()->first();
        $this->actingAsUser($user);

        $this->jsonApiRaw('get', "/api/hawki/v1/assistant-versions/{$version->id}?include=assistant_avatar")
            ->assertOk()
            ->assertJsonPath('data.relationships.assistant_avatar.data', null);
    }

    public function testIncludeAssistantAvatarReturnsTheAvatar(): void
    {
        $user = User::factory()->create();
        $assistant = Assistant::factory()->create(['creator_id' => $user->id]);
        $version = $assistant->release()->first();
        $avatar = $version->assistantAvatar()->create([
            'name' => '🧠',
            'icon_css' => 'background: hsl(45 98% 60%); color: hsl(355 75% 18%)',
        ]);
        $this->actingAsUser($user);

        $response = $this->jsonApiRaw('get', "/api/hawki/v1/assistant-versions/{$version->id}?include=assistant_avatar")
            ->assertOk();

        $response->assertJsonPath('data.relationships.assistant_avatar.data', [
            'type' => 'assistant-avatars',
            'id' => (string) $avatar->id,
        ]);

        $included = collect($response->json('included'));
        $avatarResource = $included->firstWhere('type', 'assistant-avatars');
        self::assertNotNull($avatarResource);
        self::assertSame('🧠', $avatarResource['attributes']['name']);
    }

    public function testAssistantAvatarRelatedUrlReturnsTheAvatar(): void
    {
        $user = User::factory()->create();
        $assistant = Assistant::factory()->create(['creator_id' => $user->id]);
        $version = $assistant->release()->first();
        $avatar = $version->assistantAvatar()->create([
            'name' => '🔬',
            'icon_css' => 'background: hsl(45 98% 60%); color: hsl(355 75% 18%)',
        ]);
        $this->actingAsUser($user);

        $this->jsonApiRaw('get', "/api/hawki/v1/assistant-avatars/{$avatar->id}")
            ->assertOk()
            ->assertJsonPath('data.id', (string) $avatar->id)
            ->assertJsonPath('data.type', 'assistant-avatars');
    }

    public function testAssistantAvatarIsVisibleToAnyViewer(): void
    {
        $owner = User::factory()->create();
        $assistant = Assistant::factory()->create([
            'creator_id' => $owner->id,
            'release_stage' => AssistantReleaseStage::ORGANIZATIONAL->value,
        ]);
        $version = $assistant->release()->first();
        $version->assistantAvatar()->create([
            'name' => '🎓',
            'icon_css' => 'background: hsl(228 80% 52%); color: hsl(205 100% 88%)',
        ]);

        $viewer = User::factory()->create();
        $this->actingAsUser($viewer);

        // An unrelated viewer of a public assistant can include its release avatar via the assistant.
        $response = $this->jsonApiRaw('get', "/api/hawki/v1/assistants/{$assistant->id}?include=release.assistant_avatar")
            ->assertOk();

        $included = collect($response->json('included'));
        self::assertNotNull($included->firstWhere('type', 'assistant-avatars'));

        // Direct access to the version resource is restricted to the privileged tier.
        $this->jsonApiRaw('get', "/api/hawki/v1/assistant-versions/{$version->id}")
            ->assertForbidden();
    }
}
