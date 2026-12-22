<?php

declare(strict_types=1);

namespace Tests\Feature\Api\Assistant;

use App\Models\Assistants\Assistant;
use App\Models\Assistants\AssistantSubmissionBlock;
use App\Models\Organization;
use App\Models\User;
use App\Services\Assistant\Values\AssistantReleaseStage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\CoversNothing;
use Tests\Feature\Api\Assistant\Fixtures\Assistant as AssistantFixture;
use Tests\TestCase;

/**
 * The org-admin user block: it bars exactly assistant creation and release
 * submission, with a reason; existing drafts stay editable.
 */
#[CoversNothing()]
class AssistantSubmissionBlockTest extends TestCase
{
    use AssistantFixture;
    use RefreshDatabase;

    private User $author;

    private User $admin;

    private User $member;

    private Organization $foreignOrganization;

    private User $foreignAdmin;

    protected function setUp(): void
    {
        parent::setUp();

        $organization = Organization::first() ?? Organization::create(['name' => 'Block Org']);
        $this->author = User::factory()->create();
        $organization->users()->attach($this->author);
        $this->admin = User::factory()->create();
        $organization->users()->attach($this->admin, ['role' => 'admin']);
        $this->member = User::factory()->create();
        $organization->users()->attach($this->member);

        $this->foreignOrganization = Organization::create(['name' => 'Elsewhere']);
        $this->foreignAdmin = User::factory()->create();
        $this->foreignOrganization->users()->attach($this->foreignAdmin, ['role' => 'admin']);
    }

    public function testAnOrgAdminBlocksAUserWithAReason(): void
    {
        $this->actingAsUser($this->admin);

        $this->block($this->author, 'Repeated policy violations in submissions.')->assertCreated();

        $this->assertDatabaseHas('assistant_submission_blocks', [
            'user_id' => $this->author->id,
            'blocked_by_user_id' => $this->admin->id,
            'reason' => 'Repeated policy violations in submissions.',
            'lifted_at' => null,
        ]);
    }

    public function testABlockedUserCannotCreateAssistants(): void
    {
        $this->actingAsUser($this->admin);
        $this->block($this->author, 'Spam')->assertCreated();

        $this->actingAsUser($this->author);

        $this->jsonApiRaw('post', '/api/hawki/v1/assistants', $this->identityPayload(['handle' => 'blocked-user-handle']))
            ->assertForbidden()
            ->assertJsonPath('errors.0.detail', 'User is blocked from assistant creation and release submission: Spam');

        $this->assertDatabaseMissing('assistants', ['handle' => 'blocked-user-handle']);
    }

    public function testABlockedUserCannotSubmitReleases(): void
    {
        Queue::fake();

        $assistant = Assistant::factory()->draftOnly()->create(['creator_id' => $this->author->id]);

        $this->actingAsUser($this->admin);
        $this->block($this->author, 'Spam')->assertCreated();

        $this->actingAsUser($this->author);

        foreach (['private', 'organizational'] as $stage) {
            $this->jsonApiRaw('post', "/api/hawki/v1/assistants/{$assistant->id}/actions/release", $this->releaseDocument($assistant, $stage))
                ->assertForbidden()
                ->assertJsonPath('errors.0.detail', 'User is blocked from assistant creation and release submission: Spam');
        }

        self::assertSame(1, $assistant->assistantVersions()->count());
    }

    public function testABlockedUserKeepsEditingTheirDrafts(): void
    {
        $assistant = Assistant::factory()->released(AssistantReleaseStage::ORGANIZATIONAL)->withDraft()->create(['creator_id' => $this->author->id]);
        $draft = $assistant->draft()->first();

        $this->actingAsUser($this->admin);
        $this->block($this->author, 'Spam')->assertCreated();

        $this->actingAsUser($this->author);

        $this->jsonApiRaw('patch', "/api/hawki/v1/assistant-versions/{$draft->id}", $this->versionPayload($draft->id, ['name' => 'Still editing']))
            ->assertOk();

        // Existing releases are never touched by a block.
        $this->assertDatabaseHas('assistant_versions', ['id' => $assistant->release()->first()->id, 'release_state' => 'release', 'release_stage' => 'organizational']);
    }

    public function testOnlyOrgAdminsOfTheTargetSetAndLiftBlocks(): void
    {
        $this->actingAsUser($this->admin);
        $this->block($this->author, 'Spam')->assertCreated();

        foreach ([$this->member, $this->foreignAdmin, $this->author] as $actor) {
            $this->actingAsUser($actor);

            $this->block(User::factory()->create(), 'nope')->assertForbidden();
            $this->unblock($this->author)->assertForbidden();
        }

        $this->assertDatabaseHas('assistant_submission_blocks', ['user_id' => $this->author->id, 'lifted_at' => null]);
    }

    public function testAReasonIsRequired(): void
    {
        $this->actingAsUser($this->admin);

        $this->jsonApiRaw('post', '/api/hawki/v1/assistant-submission-blocks/actions/block', [
            'data' => ['type' => 'assistant-submission-blocks', 'attributes' => ['userId' => $this->author->id]],
        ])
            ->assertUnprocessable()
            ->assertJsonPath('errors.0.source.pointer', '/data/attributes/reason');

        $this->jsonApiRaw('post', '/api/hawki/v1/assistant-submission-blocks/actions/block', [
            'data' => ['type' => 'assistant-submission-blocks', 'attributes' => ['userId' => 999999, 'reason' => 'x']],
        ])->assertUnprocessable();
    }

    public function testLiftingABlockKeepsTheRowAndReenablesTheUser(): void
    {
        $this->actingAsUser($this->admin);
        $this->block($this->author, 'Spam')->assertCreated();

        $this->unblock($this->author)->assertOk();

        // The row is the audit trail an appeal needs.
        $block = AssistantSubmissionBlock::query()->where('user_id', $this->author->id)->firstOrFail();
        self::assertNotNull($block->lifted_at);

        $this->actingAsUser($this->author);
        $this->jsonApiRaw('post', '/api/hawki/v1/assistants', $this->identityPayload(['handle' => 'unblocked-user']))->assertCreated();

        // A re-block overwrites the reason and clears lifted_at.
        $this->actingAsUser($this->admin);
        $this->block($this->author, 'Again')->assertCreated();

        $block->refresh();
        self::assertSame('Again', $block->reason);
        self::assertNull($block->lifted_at);
        self::assertSame(1, AssistantSubmissionBlock::query()->where('user_id', $this->author->id)->count());
    }

    /** The admin's block list and the builder's block-state read ask for the newest blocks first. */
    public function testTheIndexSortsNewestFirst(): void
    {
        $this->actingAsUser($this->admin);
        $this->block($this->author, 'Spam')->assertCreated();
        $this->travel(1)->seconds();
        $this->block($this->member, 'Flooding')->assertCreated();

        $response = $this->jsonApiRaw('get', '/api/hawki/v1/assistant-submission-blocks?sort=-created_at&include=user')->assertOk();

        self::assertSame(
            [(string) $this->member->id, (string) $this->author->id],
            [$response->json('data.0.relationships.user.data.id'), $response->json('data.1.relationships.user.data.id')]
        );
    }

    public function testTheIndexIsPolicyScoped(): void
    {
        $this->actingAsUser($this->admin);
        $this->block($this->author, 'Spam')->assertCreated();
        $this->actingAsUser($this->foreignAdmin);
        $this->block($this->foreignAdmin, 'Self')->assertCreated();

        // Org admins see their organizations' blocks, never another organization's.
        $this->actingAsUser($this->admin);
        $response = $this->jsonApiRaw('get', '/api/hawki/v1/assistant-submission-blocks?include=user')->assertOk();
        self::assertCount(1, $response->json('data'));
        self::assertSame((string) $this->author->id, $response->json('data.0.relationships.user.data.id'));
        self::assertSame('Spam', $response->json('data.0.attributes.reason'));

        // Everyone else sees exactly their own row — the blocked state made visible.
        $this->actingAsUser($this->author);
        $own = $this->jsonApiRaw('get', '/api/hawki/v1/assistant-submission-blocks')->assertOk();
        self::assertSame('Spam', $own->json('data.0.attributes.reason'));

        $this->actingAsUser($this->member);
        $this->jsonApiRaw('get', '/api/hawki/v1/assistant-submission-blocks')
            ->assertOk()
            ->assertJsonCount(0, 'data');
    }

    private function block(User $target, string $reason): \Illuminate\Testing\TestResponse
    {
        return $this->jsonApiRaw('post', '/api/hawki/v1/assistant-submission-blocks/actions/block', [
            'data' => ['type' => 'assistant-submission-blocks', 'attributes' => ['userId' => $target->id, 'reason' => $reason]],
        ]);
    }

    private function unblock(User $target): \Illuminate\Testing\TestResponse
    {
        return $this->jsonApiRaw('post', '/api/hawki/v1/assistant-submission-blocks/actions/unblock', [
            'data' => ['type' => 'assistant-submission-blocks', 'attributes' => ['userId' => $target->id]],
        ]);
    }

    private function releaseDocument(Assistant $assistant, string $stage): array
    {
        return ['data' => ['type' => 'assistants', 'id' => (string) $assistant->id, 'attributes' => ['release_stage' => $stage]]];
    }
}
