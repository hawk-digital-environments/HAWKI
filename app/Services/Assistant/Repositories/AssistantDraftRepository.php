<?php

declare(strict_types=1);

namespace App\Services\Assistant\Repositories;

use App\Models\Assistants\Assistant;
use App\Models\Assistants\AssistantAttachment;
use App\Models\Assistants\AssistantVersion;
use App\Services\Assistant\Values\AssistantReleaseStage;
use App\Services\Assistant\Values\AssistantReleaseState;
use Illuminate\Database\DatabaseManager;
use Illuminate\Support\Str;

class AssistantDraftRepository
{
    public function __construct(
        private readonly DatabaseManager $db,
    ) {
    }

    /**
     * @template TReturn
     *
     * @param callable(): TReturn $callback
     *
     * @return TReturn
     */
    public function transaction(callable $callback): mixed
    {
        return $this->db->transaction($callback);
    }

    public function afterCommit(callable $callback): void
    {
        $this->db->afterCommit($callback);
    }
    public function createEmpty(Assistant $identity): AssistantVersion
    {
        /** @var AssistantVersion $draft */
        $draft = AssistantVersion::unguarded(static fn (): AssistantVersion => AssistantVersion::query()->create([
            'assistant_id' => $identity->id,
            'release_state' => AssistantReleaseState::DRAFT,
            'release_stage' => AssistantReleaseStage::DRAFT,
            'version' => 0,
        ]));

        return $draft;
    }

    public function cloneRow(
        AssistantVersion $source,
        AssistantReleaseState $targetState,
        AssistantReleaseStage $targetStage,
        ?string $releaseNote = null,
    ): AssistantVersion {
        /** @var AssistantVersion $clone */
        $clone = AssistantVersion::unguarded(static fn (): AssistantVersion => AssistantVersion::query()->create([
            'assistant_id' => $source->assistant_id,
            'release_state' => $targetState,
            'release_stage' => $targetStage,
            'version' => $source->version,
            'name' => $source->name,
            'system_prompt' => $source->system_prompt,
            'greeting' => $source->greeting,
            'description' => $source->description,
            'detail_description' => $source->detail_description,
            'allow_remix' => $source->allow_remix,
            'category_id' => $source->category_id,
            'allow_model_select' => $source->allow_model_select,
            'model' => $source->model,
            'max_tokens' => $source->max_tokens,
            'temp' => $source->temp,
            'top_p' => $source->top_p,
            'capabilities' => $source->capabilities,
            'warning' => null,
            'release_note' => $releaseNote,
            'published_at' => null,
        ]));

        return $clone;
    }

    /**
     * Clones the content-row children from $source to $target. Attachments get
     * fresh UUIDs with all rag_* columns reset to null; the returned source→target
     * copy map feeds the after-commit file-copy listener. Remix passes
     * `$includeTools = false`: tools travel only through its organization gate.
     *
     * @return list<array{sourceUuid: string, targetAttachmentId: int, filename: string, userId: int}>
     */
    public function cloneChildren(
        AssistantVersion $source,
        AssistantVersion $target,
        bool $includeAttachments = true,
        bool $includeTools = true,
    ): array {
        $source->loadMissing([
            'ai_tools',
            'assistantTags',
            'settingValues',
            'assistantAvatar',
            'assistantUserPrompts',
            'assistantAttachments',
        ]);

        if ($includeTools && $source->ai_tools->isNotEmpty()) {
            $target->ai_tools()->sync($source->ai_tools->pluck('id')->all());
        }

        if ($source->assistantTags->isNotEmpty()) {
            $target->assistantTags()->sync($source->assistantTags->pluck('id')->all());
        }

        foreach ($source->settingValues as $settingValue) {
            $target->settingValues()->create([
                'setting_id' => $settingValue->setting_id,
                'value' => $settingValue->value,
            ]);
        }

        if (null !== $source->assistantAvatar) {
            $target->assistantAvatar()->create([
                'name' => $source->assistantAvatar->name,
                'icon_css' => $source->assistantAvatar->icon_css,
            ]);
        }

        foreach ($source->assistantUserPrompts as $prompt) {
            $target->assistantUserPrompts()->create([
                'text' => $prompt->text,
            ]);
        }

        $copyMap = [];
        if ($includeAttachments) {
            foreach ($source->assistantAttachments as $attachment) {
                $newUuid = Str::uuid()->toString();
                /** @var AssistantAttachment $cloned */
                $cloned = $target->assistantAttachments()->create([
                    'user_id' => $attachment->user_id,
                    'uuid' => $newUuid,
                    'name' => $attachment->name,
                    'type' => $attachment->type,
                    'mime' => $attachment->mime,
                ]);

                $copyMap[] = [
                    'sourceUuid' => $attachment->uuid,
                    'targetAttachmentId' => $cloned->id,
                    'filename' => $attachment->name,
                    'userId' => $attachment->user_id,
                ];
            }
        }

        return $copyMap;
    }

    /**
     * Deletes a content row and its children. Attachments are deleted row by
     * row so AssistantAttachmentDeletingEvent fires for each stored file and
     * RAG document.
     */
    public function deleteCascade(AssistantVersion $row): void
    {
        $row->assistantAttachments()->get()
            ->each(static fn (AssistantAttachment $attachment) => $attachment->delete());

        $row->delete();
    }

    public function findVersion(int $versionRowId): ?AssistantVersion
    {
        return AssistantVersion::query()->find($versionRowId);
    }
}
