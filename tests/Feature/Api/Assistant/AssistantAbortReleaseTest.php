<?php

declare(strict_types=1);

namespace Tests\Feature\Api\Assistant;

use App\Models\Assistants\Assistant;
use App\Models\Assistants\AssistantReview;
use App\Models\Assistants\AssistantVersion;
use App\Models\Organization;
use App\Models\User;
use App\Services\Assistant\Values\AssistantReleaseStage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\CoversNothing;
use Tests\Feature\Api\Assistant\Fixtures\Assistant as AssistantFixture;
use Tests\TestCase;

/**
 * `POST /assistants/{id}/actions/abort-release` — the private-path abort:
 * the author (or an org admin) stops a private release in preparation. A
 * release that rides a review is the reviewer's to abort.
 */
#[CoversNothing()]
class AssistantAbortReleaseTest extends TestCase
{
    use AssistantFixture;
    use RefreshDatabase;

    public function testTheAuthorAbortsAPrivateReleaseInPreparation(): void
    {
        Queue::fake();

        $owner = User::factory()->create();
        $assistant = Assistant::factory()->released(AssistantReleaseStage::PRIVATE, ['name' => 'Live'])->withDraft(['name' => 'Next'])->create(['creator_id' => $owner->id]);
        $liveId = $assistant->release()->first()->id;

        $this->actingAsUser($owner);
        $this->startPrivateRelease($assistant)->assertOk();

        $approvedId = (int) AssistantVersion::query()->where('assistant_id', $assistant->id)->where('release_state', 'approved')->value('id');

        $this->jsonApiRaw('post', "/api/hawki/v1/assistants/{$assistant->id}/actions/abort-release")
            ->assertOk()
            ->assertJsonPath('data.attributes.draft_locked', false)
            ->assertJsonPath('data.attributes.lock_reason', null);

        $this->assertDatabaseMissing('assistant_versions', ['id' => $approvedId]);
        // The old release stays live.
        $this->assertDatabaseHas('assistant_versions', ['id' => $liveId, 'release_state' => 'release', 'name' => 'Live']);

        // The draft is editable again; resubmission is a fresh private run.
        $this->jsonApiRaw('patch', "/api/hawki/v1/assistant-versions/{$assistant->draft()->value('id')}", $this->versionPayload((int) $assistant->draft()->value('id'), ['name' => 'Retried']))
            ->assertOk();
        $this->startPrivateRelease($assistant)->assertOk();
        self::assertSame(1, AssistantVersion::query()->where('assistant_id', $assistant->id)->where('release_state', 'approved')->count());
    }

    public function testAnOrgAdminCanAbortAPrivateRelease(): void
    {
        Queue::fake();

        $organization = Organization::first() ?? Organization::create(['name' => 'Abort Org']);
        $admin = User::factory()->create();
        $organization->users()->attach($admin, ['role' => 'admin']);

        $assistant = Assistant::factory()->withDraft(['organization_id' => $organization->id])->create();
        $this->actingAsUser($assistant->creator);
        $this->startPrivateRelease($assistant)->assertOk();

        $this->actingAsUser($admin);
        $this->jsonApiRaw('post', "/api/hawki/v1/assistants/{$assistant->id}/actions/abort-release")->assertOk();

        self::assertSame(0, AssistantVersion::query()->where('assistant_id', $assistant->id)->where('release_state', 'approved')->count());
    }

    public function testAbortReleaseIsClosedToEveryoneElse(): void
    {
        Queue::fake();

        $assistant = Assistant::factory()->withDraft()->create();
        $this->actingAsUser($assistant->creator);
        $this->startPrivateRelease($assistant)->assertOk();

        $this->actingAsUser(User::factory()->create());
        $this->jsonApiRaw('post', "/api/hawki/v1/assistants/{$assistant->id}/actions/abort-release")->assertForbidden();

        self::assertSame(1, AssistantVersion::query()->where('assistant_id', $assistant->id)->where('release_state', 'approved')->count());
    }

    public function testThePrivateAbortDeflectsWhenAReviewGatesTheRelease(): void
    {
        Queue::fake();

        $owner = User::factory()->create();
        $organization = Organization::first() ?? Organization::create(['name' => 'Abort Org']);
        $admin = User::factory()->create();
        $organization->users()->attach($admin, ['role' => 'admin']);

        $assistant = Assistant::factory()->draftOnly(['organization_id' => $organization->id])->create(['creator_id' => $owner->id]);
        $draftId = (int) $assistant->draft()->value('id');

        $this->actingAsUser($owner);
        $reviewId = (int) $this->jsonApiRaw('post', "/api/hawki/v1/assistants/{$assistant->id}/actions/release", $this->releaseDocument($assistant, 'organizational'))->assertOk()->json('meta.review.id');

        $this->actingAsUser($admin);
        $this->jsonApiRaw('post', "/api/hawki/v1/assistant-reviews/{$reviewId}/transitions/open", [])->assertOk();
        $this->jsonApiRaw('post', "/api/hawki/v1/assistant-reviews/{$reviewId}/transitions/approve", [])->assertOk();

        // The release rides a review: the identity action points at the transition.
        $this->jsonApiRaw('post', "/api/hawki/v1/assistants/{$assistant->id}/actions/abort-release")
            ->assertUnprocessable()
            ->assertJsonPath('errors.0.detail', "Assistant {$assistant->id} release is gated by an approved review; use the review abort transition instead.");

        self::assertSame(1, AssistantVersion::query()->where('assistant_id', $assistant->id)->where('release_state', 'approved')->count());
        $this->assertDatabaseHas('assistant_versions', ['id' => $draftId, 'release_state' => 'draft']);
    }

    public function testAbortWithoutAReleaseInPreparationIsUnprocessable(): void
    {
        $owner = User::factory()->create();
        $assistant = Assistant::factory()->draftOnly()->create(['creator_id' => $owner->id]);

        $this->actingAsUser($owner);

        $this->jsonApiRaw('post', "/api/hawki/v1/assistants/{$assistant->id}/actions/abort-release")
            ->assertUnprocessable()
            ->assertJsonPath('errors.0.detail', "Assistant {$assistant->id} has no release currently in preparation.");
    }

    private function startPrivateRelease(Assistant $assistant): \Illuminate\Testing\TestResponse
    {
        return $this->jsonApiRaw('post', "/api/hawki/v1/assistants/{$assistant->id}/actions/release", $this->releaseDocument($assistant, 'private'));
    }

    private function releaseDocument(Assistant $assistant, string $stage): array
    {
        return ['data' => ['type' => 'assistants', 'id' => (string) $assistant->id, 'attributes' => ['release_stage' => $stage]]];
    }
}
