<?php

declare(strict_types=1);

namespace Tests\Feature\Api\Assistant;

use App\Models\Assistants\Assistant;
use App\Models\Assistants\AssistantReview;
use App\Models\Organization;
use App\Models\User;
use App\Services\Assistant\Events\AssistantReleaseStageChangedEvent;
use App\Services\Assistant\Values\AssistantReleaseStage;
use App\Services\Assistant\Values\AssistantReviewStatus;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use PHPUnit\Framework\Attributes\CoversNothing;
use Tests\TestCase;

/**
 * `POST /assistants/{id}/actions/unpublish` — the only demotion: an org
 * admin lowers the live release row's stage to private. Content, the draft,
 * and every review row stay as they are.
 */
#[CoversNothing()]
class AssistantUnpublishTest extends TestCase
{
    use RefreshDatabase;

    public function testAnOrgAdminUnpublishesTheReleaseRow(): void
    {
        Event::fake([AssistantReleaseStageChangedEvent::class]);

        $owner = User::factory()->create();
        $organization = Organization::first() ?? Organization::create(['name' => 'Unpublish Org']);
        $admin = User::factory()->create();
        $organization->users()->attach($admin, ['role' => 'admin']);

        $assistant = Assistant::factory()
            ->released(AssistantReleaseStage::FEDERATED, ['name' => 'Content', 'creator_id' => $owner->id, 'organization_id' => $organization->id])
            ->withDraft(['name' => 'Draft'])
            ->create();
        AssistantReview::unguarded(static fn () => AssistantReview::query()->create([
            'assistant_id' => $assistant->id,
            'status' => AssistantReviewStatus::DENIED,
            'message' => 'Earlier decision',
        ]));

        $this->actingAsUser($admin);

        $this->jsonApiRaw('post', "/api/hawki/v1/assistants/{$assistant->id}/actions/unpublish", [
            'data' => ['type' => 'assistants', 'id' => (string) $assistant->id, 'attributes' => ['note' => 'Outdated']],
        ])
            ->assertOk();

        $release = $assistant->release()->first();
        self::assertSame(AssistantReleaseStage::PRIVATE, $release->release_stage);
        self::assertSame('Content', $release->name);
        self::assertSame(1, $assistant->draft()->count());
        $this->assertDatabaseHas('assistant_reviews', ['assistant_id' => $assistant->id, 'status' => AssistantReviewStatus::DENIED->value, 'message' => 'Earlier decision']);

        Event::assertDispatched(AssistantReleaseStageChangedEvent::class);

        // Unpublished means out of the store: a stranger loses sight of the identity.
        $this->actingAsUser(User::factory()->create());
        $this->jsonApiRaw('get', "/api/hawki/v1/assistants/{$assistant->id}")->assertForbidden();
    }

    public function testUnpublishIsAnOrgAdminTool(): void
    {
        $owner = User::factory()->create();
        $organization = Organization::first() ?? Organization::create(['name' => 'Unpublish Org']);
        $member = User::factory()->create();
        $organization->users()->attach($member);
        $foreignOrganization = Organization::create(['name' => 'Elsewhere']);
        $foreignAdmin = User::factory()->create();
        $foreignOrganization->users()->attach($foreignAdmin, ['role' => 'admin']);

        $assistant = Assistant::factory()
            ->released(AssistantReleaseStage::ORGANIZATIONAL, ['organization_id' => $organization->id])
            ->create(['creator_id' => $owner->id]);

        foreach ([$owner, $member, $foreignAdmin, User::factory()->create()] as $actor) {
            $this->actingAsUser($actor);
            $this->jsonApiRaw('post', "/api/hawki/v1/assistants/{$assistant->id}/actions/unpublish")->assertForbidden();
        }

        $this->assertDatabaseHas('assistant_versions', ['id' => $assistant->release()->first()->id, 'release_stage' => 'organizational']);
    }

    public function testUnpublishWithoutAReleaseIsUnprocessable(): void
    {
        $organization = Organization::first() ?? Organization::create(['name' => 'Unpublish Org']);
        $admin = User::factory()->create();
        $organization->users()->attach($admin, ['role' => 'admin']);

        $assistant = Assistant::factory()->draftOnly(['organization_id' => $organization->id])->create();

        $this->actingAsUser($admin);

        $this->jsonApiRaw('post', "/api/hawki/v1/assistants/{$assistant->id}/actions/unpublish")
            ->assertUnprocessable()
            ->assertJsonPath('errors.0.detail', "Assistant {$assistant->id} has no published release row.");
    }
}
