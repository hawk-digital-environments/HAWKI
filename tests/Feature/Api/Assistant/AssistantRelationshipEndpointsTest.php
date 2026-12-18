<?php

declare(strict_types=1);

namespace Tests\Feature\Api\Assistant;

use App\Models\Assistants\Assistant;
use App\Models\Assistants\AssistantTag;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\CoversNothing;
use Tests\Feature\Api\Assistant\Fixtures\Assistant as AssistantFixture;
use Tests\TestCase;

#[CoversNothing()]
class AssistantRelationshipEndpointsTest extends TestCase
{
    use AssistantFixture;
    use RefreshDatabase;

    public function testOwnerCanAttachAndDetachAiTools(): void
    {
        $owner = User::factory()->create();
        $assistant = Assistant::factory()->draftOnly()->create(['creator_id' => $owner->id]);
        $draft = $assistant->draft()->first();
        $tool = $this->createAiTool();

        $this->actingAsUser($owner);

        $this->jsonApiRaw('patch', "/api/hawki/v1/assistant-versions/{$draft->id}", $this->versionPayload($draft->id, [], [
            'ai_tools' => $this->toMany('ai-tools', [$tool->id]),
        ]))->assertSuccessful();

        $this->assertDatabaseHas('assistant_tools', [
            'assistant_version_id' => $draft->id,
            'ai_tool_id' => $tool->id,
        ]);

        $this->jsonApiRaw('patch', "/api/hawki/v1/assistant-versions/{$draft->id}", $this->versionPayload($draft->id, [], [
            'ai_tools' => $this->toMany('ai-tools', []),
        ]))->assertSuccessful();

        $this->assertDatabaseMissing('assistant_tools', [
            'assistant_version_id' => $draft->id,
            'ai_tool_id' => $tool->id,
        ]);
    }

    public function testNonOwnerCannotAttachAiTools(): void
    {
        $owner = User::factory()->create();
        $assistant = Assistant::factory()->withDraft()->create([
            'creator_id' => $owner->id,
            'release_stage' => 'organizational',
        ]);
        $draft = $assistant->draft()->first();
        $tool = $this->createAiTool();

        $other = User::factory()->create();
        // The tool must be visible to the caller so the 403 genuinely comes
        // from the ownership policy, not from tool discovery.
        $this->actingAsUser($other);

        $this->jsonApiRaw('post', "/api/hawki/v1/assistant-versions/{$draft->id}/relationships/ai-tools", [
            'data' => [['type' => 'ai-tools', 'id' => (string) $tool->id]],
        ])->assertForbidden();
    }

    public function testOwnerCanAttachAndDetachAssistantTags(): void
    {
        $owner = User::factory()->create();
        $assistant = Assistant::factory()->draftOnly()->create(['creator_id' => $owner->id]);
        $draft = $assistant->draft()->first();
        $tag = AssistantTag::create(['text' => 'php']);

        $this->actingAsUser($owner);

        $this->jsonApiRaw('patch', "/api/hawki/v1/assistant-versions/{$draft->id}", $this->versionPayload($draft->id, [], [
            'assistant_tags' => $this->toMany('assistant-tags', [$tag->id]),
        ]))->assertSuccessful();

        $this->assertDatabaseHas('assistant_tag', [
            'assistant_version_id' => $draft->id,
            'tag_id' => $tag->id,
        ]);

        $this->jsonApiRaw('patch', "/api/hawki/v1/assistant-versions/{$draft->id}", $this->versionPayload($draft->id, [], [
            'assistant_tags' => $this->toMany('assistant-tags', []),
        ]))->assertSuccessful();

        $this->assertDatabaseMissing('assistant_tag', [
            'assistant_version_id' => $draft->id,
            'tag_id' => $tag->id,
        ]);
    }

    public function testNonPrivilegedUserCannotAttachAssistantTags(): void
    {
        $owner = User::factory()->create();
        $assistant = Assistant::factory()->withDraft()->create([
            'creator_id' => $owner->id,
            'release_stage' => 'organizational',
        ]);
        $draft = $assistant->draft()->first();
        $tag = AssistantTag::create(['text' => 'php']);

        $other = User::factory()->create();
        $this->actingAsUser($other);

        $this->jsonApiRaw('post', "/api/hawki/v1/assistant-versions/{$draft->id}/relationships/assistant-tags", [
            'data' => [['type' => 'assistant-tags', 'id' => (string) $tag->id]],
        ])->assertForbidden();
    }
}
