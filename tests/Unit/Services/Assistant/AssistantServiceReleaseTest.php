<?php

declare(strict_types=1);

namespace Tests\Unit\Services\Assistant;

use App\Models\Assistants\Assistant;
use App\Services\Assistant\AssistantService;
use App\Services\Assistant\Events\AssistantReleaseStageChangedEvent;
use App\Services\Assistant\Events\AssistantReviewSubmittedEvent;
use App\Services\Assistant\Exceptions\AssistantDraftMissingException;
use App\Services\Assistant\Values\AssistantReleaseStage;
use App\Services\Assistant\Values\AssistantReleaseState;
use App\Services\Assistant\Values\AssistantReviewStatus;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use PHPUnit\Framework\Attributes\CoversClass;
use Tests\TestCase;

#[CoversClass(AssistantService::class)]
class AssistantServiceReleaseTest extends TestCase
{
    use RefreshDatabase;

    public function testItDemotesToPrivateOnUnpublish(): void
    {
        $assistant = Assistant::factory()->create([
            'release_stage' => AssistantReleaseStage::ORGANIZATIONAL->value,
        ]);

        Event::fake([AssistantReleaseStageChangedEvent::class]);

        app(AssistantService::class)->unpublish($assistant);

        $this->assertDatabaseHas('assistant_versions', [
            'assistant_id' => $assistant->id,
            'release_state' => AssistantReleaseState::RELEASE->value,
            'release_stage' => AssistantReleaseStage::PRIVATE->value,
        ]);

        Event::assertDispatched(AssistantReleaseStageChangedEvent::class);
    }

    public function testReleaseRecordsNoteOnDraftVersion(): void
    {
        $assistant = Assistant::factory()->draftOnly()->create();

        Event::fake([AssistantReleaseStageChangedEvent::class]);

        app(AssistantService::class)->release($assistant, AssistantReleaseStage::PRIVATE, 'Fixed the greeting');

        $draft = $assistant->draft()->firstOrFail();
        static::assertSame('Fixed the greeting', $draft->release_note);

        $this->assertDatabaseHas('assistant_versions', [
            'assistant_id' => $assistant->id,
            'release_state' => AssistantReleaseState::APPROVED->value,
            'release_stage' => AssistantReleaseStage::PRIVATE->value,
        ]);
    }

    public function testReleaseRecordsNoteAndOpensReviewForPublicTarget(): void
    {
        $assistant = Assistant::factory()->withDraft()->create([
            'release_stage' => AssistantReleaseStage::PRIVATE->value,
        ]);

        Event::fake([AssistantReviewSubmittedEvent::class, AssistantReleaseStageChangedEvent::class]);

        app(AssistantService::class)->release($assistant, AssistantReleaseStage::ORGANIZATIONAL, 'Ready for the org');

        // Live release row stays untouched while the review is open.
        $this->assertDatabaseHas('assistant_versions', [
            'assistant_id' => $assistant->id,
            'release_state' => AssistantReleaseState::RELEASE->value,
            'release_stage' => AssistantReleaseStage::PRIVATE->value,
        ]);

        $draft = $assistant->draft()->firstOrFail();
        static::assertSame('Ready for the org', $draft->release_note);

        $this->assertDatabaseHas('assistant_reviews', [
            'assistant_id' => $assistant->id,
            'assistant_version_id' => $draft->id,
            'status' => AssistantReviewStatus::OPEN->value,
            'requested_release_stage' => AssistantReleaseStage::ORGANIZATIONAL->value,
        ]);

        Event::assertDispatched(AssistantReviewSubmittedEvent::class);
        Event::assertNotDispatched(AssistantReleaseStageChangedEvent::class);
    }

    public function testItLeavesReleaseNoteNullWhenTheReleaseCarriesNoNote(): void
    {
        $assistant = Assistant::factory()->draftOnly()->create();

        app(AssistantService::class)->release($assistant, AssistantReleaseStage::PRIVATE);

        $draft = $assistant->draft()->firstOrFail();
        static::assertNull($draft->release_note);
    }

    public function testReleaseThrowsWhenNoDraftRowExists(): void
    {
        $assistant = Assistant::factory()->bare()->create();

        $this->expectException(AssistantDraftMissingException::class);

        app(AssistantService::class)->release($assistant, AssistantReleaseStage::PRIVATE, 'First publish');
    }
}
