<?php

declare(strict_types=1);

namespace Tests\Feature\Api\Assistant;

use App\Models\Assistants\Assistant;
use App\Models\Organization;
use App\Models\User;
use App\Services\Assistant\Values\AssistantReleaseStage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\CoversNothing;
use Tests\Feature\Api\Assistant\Fixtures\Assistant as AssistantFixture;
use Tests\TestCase;

/**
 * The release row's `warning`: the author's tool to alert users of known
 * problems — author and org admin, on the release row, without a review
 * round. It is the only writable field of a release row.
 */
#[CoversNothing()]
class AssistantWarningTest extends TestCase
{
    use AssistantFixture;
    use RefreshDatabase;

    public function testTheAuthorSetsAndClearsTheWarningOfTheLiveRelease(): void
    {
        $owner = User::factory()->create();
        $assistant = Assistant::factory()->released(AssistantReleaseStage::ORGANIZATIONAL)->withDraft()->create(['creator_id' => $owner->id]);
        $release = $assistant->release()->first();

        $this->actingAsUser($owner);

        $this->jsonApiRaw('patch', "/api/hawki/v1/assistant-versions/{$release->id}", $this->versionPayload($release->id, ['warning' => 'Answers may cite outdated sources.']))
            ->assertOk()
            ->assertJsonPath('data.attributes.warning', 'Answers may cite outdated sources.');

        // No review round: the draft and the review history stay untouched.
        self::assertSame(0, $assistant->reviews()->count());

        $this->jsonApiRaw('patch', "/api/hawki/v1/assistant-versions/{$release->id}", $this->versionPayload($release->id, ['warning' => '   ']))
            ->assertOk()
            ->assertJsonPath('data.attributes.warning', null);
    }

    public function testAnOrgAdminSetsTheWarning(): void
    {
        $organization = Organization::first() ?? Organization::create(['name' => 'Warning Org']);
        $admin = User::factory()->create();
        $organization->users()->attach($admin, ['role' => 'admin']);

        $assistant = Assistant::factory()->released(AssistantReleaseStage::ORGANIZATIONAL, ['organization_id' => $organization->id])->create();
        $release = $assistant->release()->first();

        $this->actingAsUser($admin);

        $this->jsonApiRaw('patch', "/api/hawki/v1/assistant-versions/{$release->id}", $this->versionPayload($release->id, ['warning' => 'Under maintenance.']))
            ->assertOk();
    }

    public function testTheWarningIsClosedToEditShareesAndStrangers(): void
    {
        $owner = User::factory()->create();
        $editor = User::factory()->create();
        $assistant = Assistant::factory()->released(AssistantReleaseStage::ORGANIZATIONAL)->withDraft()->create(['creator_id' => $owner->id]);
        $assistant->sharedUsers()->attach($editor->id, ['can_edit' => true]);
        $release = $assistant->release()->first();

        // The sharee edits the draft, never the live release.
        $this->actingAsUser($editor);
        $this->jsonApiRaw('patch', "/api/hawki/v1/assistant-versions/{$release->id}", $this->versionPayload($release->id, ['warning' => 'nope']))->assertForbidden();

        $this->actingAsUser(User::factory()->create());
        $this->jsonApiRaw('patch', "/api/hawki/v1/assistant-versions/{$release->id}", $this->versionPayload($release->id, ['warning' => 'nope']))->assertForbidden();

        $this->assertDatabaseHas('assistant_versions', ['id' => $release->id, 'warning' => null]);
    }

    public function testTheReleaseRowTakesNothingBesideTheWarning(): void
    {
        $owner = User::factory()->create();
        $assistant = Assistant::factory()->released(AssistantReleaseStage::ORGANIZATIONAL)->create(['creator_id' => $owner->id]);
        $release = $assistant->release()->first();

        $this->actingAsUser($owner);

        $this->jsonApiRaw('patch', "/api/hawki/v1/assistant-versions/{$release->id}", $this->versionPayload($release->id, [
            'warning' => 'fine',
            'name' => 'Not fine',
        ]))->assertUnprocessable();

        $this->assertDatabaseHas('assistant_versions', ['id' => $release->id, 'name' => $release->getRawOriginal('name'), 'warning' => null]);
    }

    public function testTheWarningIsNotADraftField(): void
    {
        $owner = User::factory()->create();
        $assistant = Assistant::factory()->draftOnly()->create(['creator_id' => $owner->id]);
        $draft = $assistant->draft()->first();

        $this->actingAsUser($owner);

        $this->jsonApiRaw('patch', "/api/hawki/v1/assistant-versions/{$draft->id}", $this->versionPayload($draft->id, ['warning' => 'early']))
            ->assertUnprocessable();
    }

    public function testViewersSeeTheWarningOfAPublicRelease(): void
    {
        $owner = User::factory()->create();
        $assistant = Assistant::factory()->released(AssistantReleaseStage::ORGANIZATIONAL, ['warning' => 'Known issue.'])->create(['creator_id' => $owner->id]);

        $this->actingAsUser(User::factory()->create());

        $this->jsonApiRaw('get', "/api/hawki/v1/assistants/{$assistant->id}?include=release")
            ->assertOk()
            ->assertJsonPath('included.0.attributes.warning', 'Known issue.');
    }
}
