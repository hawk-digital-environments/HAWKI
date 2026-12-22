<?php

declare(strict_types=1);

namespace Tests\Unit\Services\Assistant;

use App\Models\Assistants\Assistant;
use App\Models\Assistants\AssistantReview;
use App\Models\Assistants\AssistantSetting;
use App\Models\Assistants\AssistantTag;
use App\Models\User;
use App\Services\Assistant\AssistantDraftService;
use App\Services\Assistant\Events\AssistantDraftCreatedEvent;
use App\Services\Assistant\Events\AssistantDraftDiscardedEvent;
use App\Services\Assistant\Exceptions\AssistantDraftLockedException;
use App\Services\Assistant\Exceptions\AssistantDraftNotDiscardableException;
use App\Services\Assistant\Values\AssistantLockReason;
use App\Services\Assistant\Values\AssistantReleaseStage;
use App\Services\Assistant\Values\AssistantReleaseState;
use App\Services\Assistant\Values\AssistantReviewStatus;
use Database\Factories\Assistants\AssistantFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use PHPUnit\Framework\Attributes\CoversClass;
use Tests\TestCase;

#[CoversClass(AssistantDraftService::class)]
class AssistantDraftServiceTest extends TestCase
{
    use RefreshDatabase;

    public function testCreateFromReleaseClonesAllChildrenAndResetsRagState(): void
    {
        Event::fake([AssistantDraftCreatedEvent::class]);

        $user = User::factory()->create();
        $assistant = Assistant::factory()->bare()->create(['creator_id' => $user->id]);
        $release = AssistantFactory::createContentRow(
            $assistant,
            AssistantReleaseState::RELEASE,
            AssistantReleaseStage::ORGANIZATIONAL,
            ['version' => 3, 'name' => 'Live Name', 'published_at' => now()],
        );

        $tag = AssistantTag::firstOrCreate(['text' => 'clone-tag']);
        $release->assistantTags()->attach($tag->id);

        $setting = AssistantSetting::factory()->create();
        $release->settingValues()->create(['setting_id' => $setting->getKey(), 'value' => 'de']);
        $release->assistantAvatar()->create(['name' => '🎓', 'icon_css' => 'color: red']);
        $release->assistantUserPrompts()->create(['text' => 'Starter 1']);

        $sourceAtt = $release->assistantAttachments()->create([
            'user_id' => $user->id,
            'uuid' => 'source-uuid-1',
            'name' => 'notes.pdf',
            'type' => 'document',
            'mime' => 'application/pdf',
        ]);
        $sourceAtt->forceFill(['rag_status' => 'ingested', 'rag_document_id' => 'adoc_1'])->save();

        $draft = app(AssistantDraftService::class)->createFromRelease($assistant);

        self::assertSame(AssistantReleaseState::DRAFT, $draft->release_state);
        self::assertSame(AssistantReleaseStage::DRAFT, $draft->release_stage);
        self::assertSame(3, $draft->version);
        self::assertSame('Live Name', $draft->name);
        self::assertNull($draft->published_at);

        self::assertSame([$tag->id], $draft->assistantTags()->pluck('assistant_tags.id')->all());
        self::assertSame('de', $draft->settingValues()->first()?->value);
        self::assertSame('🎓', $draft->assistantAvatar()->first()?->name);
        self::assertSame(['Starter 1'], $draft->assistantUserPrompts()->pluck('text')->all());

        $clonedAtt = $draft->assistantAttachments()->first();
        self::assertNotNull($clonedAtt);
        self::assertNotSame('source-uuid-1', $clonedAtt->uuid);
        self::assertNull($clonedAtt->rag_status);
        self::assertNull($clonedAtt->rag_document_id);

        Event::assertDispatched(AssistantDraftCreatedEvent::class, static function (AssistantDraftCreatedEvent $e) use ($draft, $clonedAtt): bool {
            $copy = $e->attachmentCopies[0] ?? null;

            return $e->draft->id === $draft->id
                && 1 === \count($e->attachmentCopies)
                && null !== $copy
                && 'source-uuid-1' === $copy->sourceUuid
                && 'assistant-source-uuid-1' === (string) $copy->sourceIdentifier()
                && $clonedAtt->id === $copy->targetAttachmentId;
        });
    }

    public function testCreateFromReleaseReplacesExistingDraft(): void
    {
        Event::fake([AssistantDraftCreatedEvent::class]);

        $assistant = Assistant::factory()
            ->released(AssistantReleaseStage::PRIVATE, ['name' => 'Live'])
            ->withDraft(['name' => 'Old Draft'])
            ->create();

        $oldDraftId = $assistant->draft()->value('id');
        $newDraft = app(AssistantDraftService::class)->createFromRelease($assistant);

        self::assertNotSame($oldDraftId, $newDraft->id);
        self::assertSame('Live', $newDraft->name);
        self::assertSame(1, $assistant->assistantVersions()->where('release_state', 'draft')->count());
    }

    public function testCreateFromReleaseBlockedWhileReviewPendingOrApprovedRowExists(): void
    {
        $assistant = Assistant::factory()->released(AssistantReleaseStage::ORGANIZATIONAL)->create();
        AssistantReview::unguarded(static fn () => AssistantReview::query()->create([
            'assistant_id' => $assistant->id,
            'status' => AssistantReviewStatus::OPEN,
        ]));

        try {
            app(AssistantDraftService::class)->createFromRelease($assistant);
            self::fail('Expected AssistantDraftLockedException');
        } catch (AssistantDraftLockedException $e) {
            self::assertSame(AssistantLockReason::REVIEW_PENDING, $e->reason);
        }

        AssistantReview::query()->where('assistant_id', $assistant->id)->delete();
        AssistantFactory::createContentRow($assistant, AssistantReleaseState::APPROVED, AssistantReleaseStage::ORGANIZATIONAL);

        try {
            app(AssistantDraftService::class)->createFromRelease($assistant);
            self::fail('Expected AssistantDraftLockedException');
        } catch (AssistantDraftLockedException $e) {
            self::assertSame(AssistantLockReason::RELEASE_IN_PREPARATION, $e->reason);
        }
    }

    public function testDiscardRejectsNonDraftAndDeletesDraft(): void
    {
        Event::fake([AssistantDraftDiscardedEvent::class]);

        $assistant = Assistant::factory()
            ->released(AssistantReleaseStage::PRIVATE)
            ->withDraft()
            ->create();

        $release = $assistant->release()->firstOrFail();
        try {
            app(AssistantDraftService::class)->discard($release);
            self::fail('Expected AssistantDraftNotDiscardableException');
        } catch (AssistantDraftNotDiscardableException) {
            // expected
        }

        $draft = $assistant->draft()->firstOrFail();
        $draftId = $draft->id;
        app(AssistantDraftService::class)->discard($draft);

        self::assertNull($assistant->draft()->first());
        Event::assertDispatched(
            AssistantDraftDiscardedEvent::class,
            static fn (AssistantDraftDiscardedEvent $e): bool => $e->discardedVersionId === $draftId,
        );
    }
}
