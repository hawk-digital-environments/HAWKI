<?php

declare(strict_types=1);

namespace Tests\Unit\Services\Assistant;

use App\Models\Assistants\Assistant;
use App\Models\Assistants\AssistantAttachment;
use App\Models\Assistants\AssistantReview;
use App\Models\Assistants\AssistantSetting;
use App\Models\Assistants\AssistantTag;
use App\Models\Assistants\AssistantVersion;
use App\Models\User;
use App\Services\Assistant\AssistantReleasePipeline;
use App\Services\Assistant\Events\AssistantReleaseAbortedEvent;
use App\Services\Assistant\Events\AssistantReleasePipelineStartedEvent;
use App\Services\Assistant\Events\AssistantReleasePublishedEvent;
use App\Services\Assistant\Exceptions\AssistantReleaseNotInPreparationException;
use App\Services\Assistant\Values\AssistantReleaseStage;
use App\Services\Assistant\Values\AssistantReleaseState;
use App\Services\Assistant\Values\AssistantReviewStatus;
use Database\Factories\Assistants\AssistantFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use PHPUnit\Framework\Attributes\CoversClass;
use Tests\TestCase;

#[CoversClass(AssistantReleasePipeline::class)]
class AssistantReleasePipelineTest extends TestCase
{
    use RefreshDatabase;

    public function testStartCreatesApprovedRowFromSourceWithResetAttachments(): void
    {
        Event::fake([AssistantReleasePipelineStartedEvent::class]);

        $user = User::factory()->create();
        $assistant = Assistant::factory()->bare()->create(['creator_id' => $user->id]);
        $draft = AssistantFactory::createContentRow($assistant, AssistantReleaseState::DRAFT, AssistantReleaseStage::DRAFT, ['version' => 2]);
        $draft->assistantAttachments()->create([
            'user_id' => $user->id, 'uuid' => 'draft-file', 'name' => 'a.pdf', 'type' => 'document', 'mime' => 'application/pdf',
        ]);

        $approved = app(AssistantReleasePipeline::class)->start($assistant, $draft, AssistantReleaseStage::ORGANIZATIONAL);

        self::assertSame(AssistantReleaseState::APPROVED, $approved->release_state);
        self::assertSame(AssistantReleaseStage::ORGANIZATIONAL, $approved->release_stage);
        self::assertSame(2, $approved->version);
        self::assertNull($approved->published_at);
        self::assertSame(1, $approved->assistantAttachments()->count());
        self::assertNotSame('draft-file', $approved->assistantAttachments()->first()->uuid);
        self::assertNull($approved->assistantAttachments()->first()->rag_status);

        Event::assertDispatched(AssistantReleasePipelineStartedEvent::class, static fn (AssistantReleasePipelineStartedEvent $e): bool => $e->approvedVersion->id === $approved->id
            && 'draft-file' === $e->attachmentCopies[0]->sourceUuid);
    }

    public function testSwapDeletesOldReleaseTogglesStateAndSyncsRollingCounter(): void
    {
        Event::fake([AssistantReleasePublishedEvent::class]);

        $assistant = Assistant::factory()->bare()->create();
        $oldRelease = AssistantFactory::createContentRow($assistant, AssistantReleaseState::RELEASE, AssistantReleaseStage::PRIVATE, ['version' => 4]);
        $oldRelease->assistantAttachments()->create([
            'user_id' => 1, 'uuid' => 'old-file', 'name' => 'old.pdf', 'type' => 'document', 'mime' => 'application/pdf',
        ]);
        $draft = AssistantFactory::createContentRow($assistant, AssistantReleaseState::DRAFT, AssistantReleaseStage::DRAFT, ['version' => 4]);
        $approved = AssistantFactory::createContentRow($assistant, AssistantReleaseState::APPROVED, AssistantReleaseStage::ORGANIZATIONAL, ['version' => 4]);

        app(AssistantReleasePipeline::class)->swap($approved);

        $approved->refresh();
        self::assertSame(AssistantReleaseState::RELEASE, $approved->release_state);
        self::assertNotNull($approved->published_at);

        self::assertNull(AssistantVersion::query()->find($oldRelease->id), 'old release row deleted');
        self::assertNull(AssistantAttachment::query()->where('uuid', 'old-file')->first(), 'old release attachments deleted');

        // Regression: draft 4 / release 4 -> both read 5.
        self::assertSame(5, $draft->refresh()->version);
        self::assertSame(5, $approved->version);
        self::assertSame(1, $assistant->assistantVersions()->where('release_state', 'release')->count());

        Event::assertDispatched(AssistantReleasePublishedEvent::class);
    }

    public function testAbortDeletesApprovedRowAndKeepsReleaseLive(): void
    {
        Event::fake([AssistantReleaseAbortedEvent::class]);

        $assistant = Assistant::factory()->released(AssistantReleaseStage::PRIVATE)->create();
        $release = $assistant->release()->firstOrFail();
        $approved = AssistantFactory::createContentRow($assistant, AssistantReleaseState::APPROVED, AssistantReleaseStage::PRIVATE);

        app(AssistantReleasePipeline::class)->abort($approved, null);

        self::assertNull(AssistantVersion::query()->find($approved->id));
        self::assertNotNull($assistant->release()->first());
        self::assertSame($release->id, $assistant->release()->first()->id);
        Event::assertDispatched(AssistantReleaseAbortedEvent::class);
    }

    public function testItLeavesTheLiveReleaseAloneWhenTheApprovedRowIsGone(): void
    {
        Event::fake([AssistantReleasePublishedEvent::class]);

        $assistant = Assistant::factory()->released(AssistantReleaseStage::PRIVATE)->create();
        $live = $assistant->release()->firstOrFail();
        $approved = AssistantFactory::createContentRow($assistant, AssistantReleaseState::APPROVED, AssistantReleaseStage::ORGANIZATIONAL);

        // The monitor loaded the row, then a reviewer's abort removed it.
        $approved->delete();

        app(AssistantReleasePipeline::class)->swap($approved);

        self::assertSame(AssistantReleaseState::RELEASE, $live->fresh()->release_state);
        Event::assertNotDispatched(AssistantReleasePublishedEvent::class);
    }

    public function testItRefusesToAbortARowThatWentLive(): void
    {
        $assistant = Assistant::factory()->released(AssistantReleaseStage::PRIVATE)->create();
        $approved = AssistantFactory::createContentRow($assistant, AssistantReleaseState::APPROVED, AssistantReleaseStage::ORGANIZATIONAL);

        // The caller loaded the row, then the swap replaced the live release with it.
        $assistant->release()->first()->delete();
        $approved->forceFill(['release_state' => AssistantReleaseState::RELEASE])->save();

        try {
            app(AssistantReleasePipeline::class)->abort($approved);
            self::fail('A live release row must not be aborted.');
        } catch (AssistantReleaseNotInPreparationException $exception) {
            self::assertSame(\sprintf('Assistant %d has no release currently in preparation.', $assistant->id), $exception->getMessage());
        }

        self::assertSame(AssistantReleaseState::RELEASE, $approved->fresh()->release_state);
    }

    public function testStartClonesTagsSettingsAndPromptsIntoApprovedRow(): void
    {
        $assistant = Assistant::factory()->bare()->create();
        $draft = AssistantFactory::createContentRow($assistant, AssistantReleaseState::DRAFT, AssistantReleaseStage::DRAFT);
        $tag = AssistantTag::firstOrCreate(['text' => 'pipeline-tag']);
        $draft->assistantTags()->attach($tag->id);
        $setting = AssistantSetting::factory()->create();
        $draft->settingValues()->create(['setting_id' => $setting->getKey(), 'value' => 'en']);
        $draft->assistantUserPrompts()->create(['text' => 'Prompt']);

        $approved = app(AssistantReleasePipeline::class)->start($assistant, $draft, AssistantReleaseStage::FEDERATED);

        self::assertSame([$tag->id], $approved->assistantTags()->pluck('assistant_tags.id')->all());
        self::assertSame('en', $approved->settingValues()->first()?->value);
        self::assertSame(['Prompt'], $approved->assistantUserPrompts()->pluck('text')->all());
    }

    public function testAbortClearsTheDerivedDraftLockWithoutReview(): void
    {
        $assistant = Assistant::factory()->released(AssistantReleaseStage::PRIVATE)->withDraft()->create();
        $approved = AssistantFactory::createContentRow($assistant, AssistantReleaseState::APPROVED, AssistantReleaseStage::PRIVATE);

        self::assertTrue($assistant->draft()->exists());
        self::assertNotNull(app(\App\Services\Assistant\Repositories\AssistantRepository::class)->draftLockReason($assistant->id));

        app(AssistantReleasePipeline::class)->abort($approved);

        self::assertNull(app(\App\Services\Assistant\Repositories\AssistantRepository::class)->draftLockReason($assistant->id));
    }

    public function testReviewApprovedForVersionIsDetected(): void
    {
        $assistant = Assistant::factory()->released(AssistantReleaseStage::PRIVATE)->create();
        $approved = AssistantFactory::createContentRow($assistant, AssistantReleaseState::APPROVED, AssistantReleaseStage::ORGANIZATIONAL);
        AssistantReview::unguarded(static fn () => AssistantReview::query()->create([
            'assistant_id' => $assistant->id,
            'assistant_version_id' => $approved->id,
            'status' => AssistantReviewStatus::APPROVED,
        ]));

        $repo = app(\App\Services\Assistant\Repositories\AssistantReviewRepository::class);
        self::assertTrue($repo->hasApprovedReviewForVersion($assistant->id, $approved->id));
        self::assertFalse($repo->hasApprovedReviewForVersion($assistant->id, 999999));
    }
}
