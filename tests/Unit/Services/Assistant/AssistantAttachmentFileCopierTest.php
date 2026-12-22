<?php

declare(strict_types=1);

namespace Tests\Unit\Services\Assistant;

use App\Models\Assistants\Assistant;
use App\Models\User;
use App\Services\Assistant\AssistantAttachmentFileCopier;
use App\Services\Assistant\Events\AssistantAttachmentStoredEvent;
use App\Services\Assistant\Repositories\AssistantRepository;
use App\Services\Assistant\Values\AssistantAttachmentCopy;
use App\Services\Assistant\Values\AssistantReleaseStage;
use App\Services\Storage\FileStorageService;
use App\Services\Storage\Values\FileReference;
use App\Services\Storage\Values\StoredFileCategory;
use App\Services\Storage\Values\StoredFileIdentifier;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\CoversClass;
use Tests\TestCase;

#[CoversClass(AssistantAttachmentFileCopier::class)]
class AssistantAttachmentFileCopierTest extends TestCase
{
    use RefreshDatabase;

    public function testItCopiesTheSourceFileUnderTheTargetsUuidAndAnnouncesTheCopy(): void
    {
        Storage::fake('local');
        Event::fake([AssistantAttachmentStoredEvent::class]);
        $storage = app(FileStorageService::class);

        $user = User::factory()->create();
        $assistant = Assistant::factory()->released(AssistantReleaseStage::PRIVATE, [])->create(['creator_id' => $user->id]);
        $row = app(AssistantRepository::class)->releaseRow($assistant->id);
        self::assertNotNull($row);

        $source = $storage->store(
            FileReference::fromContent('notes.pdf', 'hello world', 'application/pdf'),
            StoredFileCategory::ASSISTANT,
        );
        self::assertNotNull($source);

        $target = $row->assistantAttachments()->create([
            'user_id' => $user->id, 'uuid' => Str::uuid()->toString(), 'name' => 'notes.pdf', 'type' => 'document', 'mime' => 'application/pdf',
        ]);
        $copy = new AssistantAttachmentCopy($source->getIdentifier()->uuid, $target->id, $user->id);

        app(AssistantAttachmentFileCopier::class)->copyAll($assistant, $row, [$copy]);

        $copied = $storage->retrieve(StoredFileIdentifier::fromCategoryAndUuid(StoredFileCategory::ASSISTANT, $target->uuid));
        self::assertNotNull($copied);
        self::assertSame('hello world', $copied->getContent());

        Event::assertDispatched(AssistantAttachmentStoredEvent::class, static fn (AssistantAttachmentStoredEvent $e): bool => $e->assistantAttachment->id === $target->id
            && $e->uploader?->id === $user->id);
    }

    public function testItSkipsCopiesWhoseTargetRowIsGone(): void
    {
        Storage::fake('local');
        Event::fake([AssistantAttachmentStoredEvent::class]);

        $assistant = Assistant::factory()->released()->create();
        $row = app(AssistantRepository::class)->releaseRow($assistant->id);
        self::assertNotNull($row);

        app(AssistantAttachmentFileCopier::class)->copyAll($assistant, $row, [
            new AssistantAttachmentCopy('gone-source', 999999, 1),
        ]);

        Event::assertNotDispatched(AssistantAttachmentStoredEvent::class);
    }

    public function testItRethrowsAndLogsAMissingSourceFile(): void
    {
        Storage::fake('local');
        Event::fake([AssistantAttachmentStoredEvent::class]);
        Log::spy();

        $user = User::factory()->create();
        $assistant = Assistant::factory()->released()->create(['creator_id' => $user->id]);
        $row = app(AssistantRepository::class)->releaseRow($assistant->id);
        $target = $row->assistantAttachments()->create([
            'user_id' => $user->id, 'uuid' => Str::uuid()->toString(), 'name' => 'notes.pdf', 'type' => 'document', 'mime' => 'application/pdf',
        ]);

        try {
            app(AssistantAttachmentFileCopier::class)->copyAll($assistant, $row, [
                new AssistantAttachmentCopy('missing-source', $target->id, $user->id),
            ]);
            self::fail('A missing source file must fail the copy.');
        } catch (\RuntimeException) {
            // Expected: the job retries with backoff.
        }

        Log::shouldHaveReceived('error')->once()->withArgs(
            static fn (string $message, array $context): bool => 'Failed to copy a cloned assistant attachment file.' === $message
                && 'missing-source' === $context['source_uuid'],
        );
        Event::assertNotDispatched(AssistantAttachmentStoredEvent::class);
    }
}
