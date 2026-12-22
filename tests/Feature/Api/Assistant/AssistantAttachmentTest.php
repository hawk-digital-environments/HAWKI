<?php

declare(strict_types=1);

namespace Tests\Feature\Api\Assistant;

use App\Models\Assistants\Assistant;
use App\Models\Assistants\AssistantReview;
use App\Models\User;
use App\Services\Assistant\Events\AssistantUpdatedEvent;
use App\Services\Storage\FileStorageService;
use App\Services\Storage\Values\FileType;
use App\Services\Storage\Values\StoredFile;
use App\Services\Storage\Values\StoredFileCategory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Event;
use PHPUnit\Framework\Attributes\CoversNothing;
use Tests\TestCase;

/**
 * The knowledge-file endpoints on the identity (`actions/attachment`): both
 * target the identity's DRAFT row — the only editable surface.
 */
#[CoversNothing()]
class AssistantAttachmentTest extends TestCase
{
    use RefreshDatabase;

    public function testNonCreatorIsForbiddenFromUploadingAttachment(): void
    {
        $owner = User::factory()->create();
        $assistant = $this->releasedAssistantWithDraft($owner);

        $this->actingAsUser(User::factory()->create());

        $this->upload($assistant)->assertForbidden();
    }

    public function testGuestCannotUploadAttachment(): void
    {
        $assistant = $this->releasedAssistantWithDraft(User::factory()->create());

        $this->upload($assistant)->assertForbidden();
    }

    public function testUploadAttachmentRequiresFile(): void
    {
        $owner = User::factory()->create();
        $assistant = $this->releasedAssistantWithDraft($owner);

        $this->stubFileStorageForUpload();
        $this->actingAsUser($owner);

        $this->post(
            "/api/hawki/v1/assistants/{$assistant->id}/actions/attachment",
            [],
            ['Accept' => 'application/vnd.api+json'],
        )->assertStatus(422);
    }

    public function testUploadLandsOnTheDraftRowAndNeverOnTheRelease(): void
    {
        Event::fake([AssistantUpdatedEvent::class]);

        $owner = User::factory()->create();
        $assistant = $this->releasedAssistantWithDraft($owner);
        $draft = $assistant->draft()->firstOrFail();

        $this->stubFileStorageForUpload();
        $this->actingAsUser($owner);

        $this->upload($assistant)->assertSuccessful();

        $this->assertDatabaseHas('assistant_attachments', ['assistant_version_id' => $draft->id, 'name' => 'doc.pdf']);
        self::assertSame(0, $assistant->release()->first()->assistantAttachments()->count());

        Event::assertDispatched(AssistantUpdatedEvent::class, static fn (AssistantUpdatedEvent $event): bool => $event->version->id === $draft->id
            && ['assistant_attachments'] === $event->changedKeys);
    }

    public function testUploadIsRejectedWhileTheDraftIsLocked(): void
    {
        $owner = User::factory()->create();
        $assistant = $this->releasedAssistantWithDraft($owner);
        AssistantReview::unguarded(static fn () => AssistantReview::query()->create([
            'assistant_id' => $assistant->id,
            'status' => 'in_progress',
        ]));

        $this->stubFileStorageForUpload();
        $this->actingAsUser($owner);

        $this->upload($assistant)
            ->assertStatus(422)
            ->assertJsonPath('errors.0.detail', 'Assistant draft is locked (review_pending) and cannot be modified.');
    }

    public function testUploadRequiresADraft(): void
    {
        $owner = User::factory()->create();
        $assistant = Assistant::factory()->create(['creator_id' => $owner->id]);

        $this->stubFileStorageForUpload();
        $this->actingAsUser($owner);

        $this->upload($assistant)
            ->assertStatus(422)
            ->assertJsonPath('errors.0.detail', "Assistant {$assistant->id} has no draft content row.");
    }

    public function testCreatorCanDeleteOwnAttachment(): void
    {
        $owner = User::factory()->create();
        $assistant = $this->releasedAssistantWithDraft($owner);
        $draft = $assistant->draft()->firstOrFail();
        $attachment = $draft->assistantAttachments()->create($this->attachmentRow($owner, 'test-delete-'));

        $this->actingAsUser($owner);

        $this->jsonApiRaw('delete', "/api/hawki/v1/assistants/{$assistant->id}/actions/attachment", [
            'fileId' => $attachment->uuid,
        ])->assertSuccessful();

        $this->assertDatabaseMissing('assistant_attachments', ['id' => $attachment->id]);
    }

    public function testFilesOfTheReleaseRowAreNotAddressable(): void
    {
        $owner = User::factory()->create();
        $assistant = $this->releasedAssistantWithDraft($owner);
        $release = $assistant->release()->firstOrFail();
        $attachment = $release->assistantAttachments()->create($this->attachmentRow($owner, 'test-live-'));

        $this->actingAsUser($owner);

        // The live release is never edited through the draft's file action.
        $this->jsonApiRaw('delete', "/api/hawki/v1/assistants/{$assistant->id}/actions/attachment", [
            'fileId' => $attachment->uuid,
        ])->assertNotFound();

        $this->assertDatabaseHas('assistant_attachments', ['id' => $attachment->id]);
    }

    public function testNonCreatorIsForbiddenFromDeletingAttachment(): void
    {
        $owner = User::factory()->create();
        $assistant = $this->releasedAssistantWithDraft($owner);
        $attachment = $assistant->draft()->first()->assistantAttachments()->create($this->attachmentRow($owner, 'test-forbidden-'));

        $this->actingAsUser(User::factory()->create());

        $this->jsonApiRaw('delete', "/api/hawki/v1/assistants/{$assistant->id}/actions/attachment", [
            'fileId' => $attachment->uuid,
        ])->assertForbidden();
    }

    public function testGuestCannotDeleteAttachment(): void
    {
        $owner = User::factory()->create();
        $assistant = $this->releasedAssistantWithDraft($owner);
        $attachment = $assistant->draft()->first()->assistantAttachments()->create($this->attachmentRow($owner, 'test-guest-'));

        $this->jsonApiRaw('delete', "/api/hawki/v1/assistants/{$assistant->id}/actions/attachment", [
            'fileId' => $attachment->uuid,
        ])->assertForbidden();
    }

    public function testDeleteAttachmentRequiresFileId(): void
    {
        $owner = User::factory()->create();
        $assistant = $this->releasedAssistantWithDraft($owner);

        $this->actingAsUser($owner);

        $this->jsonApiRaw('delete', "/api/hawki/v1/assistants/{$assistant->id}/actions/attachment")
            ->assertStatus(422);
    }

    public function testDeleteAttachmentWithUnknownFileIdReturns404(): void
    {
        $owner = User::factory()->create();
        $assistant = $this->releasedAssistantWithDraft($owner);

        $this->actingAsUser($owner);

        $this->jsonApiRaw('delete', "/api/hawki/v1/assistants/{$assistant->id}/actions/attachment", [
            'fileId' => 'unknown-uuid',
        ])->assertNotFound();
    }

    public function testUploadAndDeleteResponsesReflectFavoritedState(): void
    {
        // Both actions answer with the refetched identity, so the schema's
        // loaderFor hook hydrates the per-user `is_favorite` flag.
        $owner = User::factory()->create();
        $assistant = $this->releasedAssistantWithDraft($owner);
        $owner->favoriteAssistants()->attach($assistant->id);
        $attachment = $assistant->draft()->first()->assistantAttachments()->create($this->attachmentRow($owner, 'test-fav-state-'));

        $this->stubFileStorageForUpload();
        $this->actingAsUser($owner);

        $this->upload($assistant)
            ->assertSuccessful()
            ->assertJsonPath('data.attributes.is_favorite', true);

        $this->jsonApiRaw('delete', "/api/hawki/v1/assistants/{$assistant->id}/actions/attachment", [
            'fileId' => $attachment->uuid,
        ])
            ->assertSuccessful()
            ->assertJsonPath('data.attributes.is_favorite', true);
    }

    /**
     * @return array<string, string|int>
     */
    private function attachmentRow(User $owner, string $uuidPrefix): array
    {
        return [
            'uuid' => $uuidPrefix . uniqid(),
            'name' => 'knowledge.pdf',
            'type' => 'document',
            'mime' => 'application/pdf',
            'user_id' => $owner->id,
        ];
    }

    private function releasedAssistantWithDraft(User $owner): Assistant
    {
        return Assistant::factory()->withDraft()->create(['creator_id' => $owner->id]);
    }

    private function upload(Assistant $assistant): \Illuminate\Testing\TestResponse
    {
        return $this->post(
            "/api/hawki/v1/assistants/{$assistant->id}/actions/attachment",
            ['file' => UploadedFile::fake()->create('doc.pdf', 10)],
            ['Accept' => 'application/vnd.api+json'],
        );
    }

    /**
     * Short-circuit the on-disk storage pipeline by returning a stubbed
     * {@see StoredFile}, and advertise a real MIME type so the production
     * `mimetypes:` rule matches the fake upload. The attachment repository is
     * left un-mocked so a real row is persisted.
     */
    private function stubFileStorageForUpload(): void
    {
        $storedFile = self::createStub(StoredFile::class);
        $storedFile->method('getUuid')->willReturn('test-upload-' . uniqid());
        $storedFile->method('getOriginalFilename')->willReturn('doc.pdf');
        $storedFile->method('getCategory')->willReturn(StoredFileCategory::ASSISTANT);
        $storedFile->method('getMimeType')->willReturn('application/pdf');
        $storedFile->method('getFileType')->willReturn(FileType::PDF);

        $this->mock(FileStorageService::class, static function ($mock) use ($storedFile): void {
            $mock->shouldReceive('getAllowedMimeTypes')->andReturn(['application/pdf']);
            $mock->shouldReceive('getMaxFileSize')->andReturn(10 * 1024 * 1024);
            $mock->shouldReceive('store')->andReturn($storedFile);
        });
    }
}
