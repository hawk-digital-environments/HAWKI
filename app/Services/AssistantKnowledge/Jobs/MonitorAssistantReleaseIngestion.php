<?php

declare(strict_types=1);

namespace App\Services\AssistantKnowledge\Jobs;

use App\Models\Assistants\AssistantAttachment;
use App\Models\Assistants\AssistantVersion;
use App\Services\Assistant\AssistantReleasePipeline;
use App\Services\Assistant\Repositories\AssistantAttachmentRepository;
use App\Services\Assistant\Repositories\AssistantDraftRepository;
use App\Services\Assistant\Values\AssistantReleaseState;
use App\Services\AssistantKnowledge\RagIngestionService;
use App\Services\Rag\Config\RagConfig;
use App\Services\Rag\Values\RagIngestionStatus;
use App\Services\Storage\FileStorageService;
use App\Services\Storage\Values\StoredFileIdentifier;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Psr\Log\LoggerInterface;

/**
 * Aggregates the per-attachment terminal rag_status of an approved content
 * row into the release pipeline's completion signal: once every attachment
 * is ingested or skipped, the swap runs. Polls at the ingestion job's own
 * cadence; retries with backoff while the approved row exists — abort is
 * the human escape hatch.
 */
class MonitorAssistantReleaseIngestion implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use SerializesModels;

    private const int POLL_DELAY_SECONDS = 10;

    /** Unlimited attempts; the approved row's existence bounds the job. */
    public int $tries = 0;

    /** @var list<int> */
    public array $backoff = [30, 60, 300, 900];

    public function __construct(
        public readonly int $assistantId,
        public readonly int $approvedVersionId,
    ) {
    }

    public function handle(
        AssistantDraftRepository $drafts,
        AssistantAttachmentRepository $attachments,
        RagIngestionService $ingestion,
        RagConfig $rag,
        FileStorageService $storage,
        AssistantReleasePipeline $pipeline,
        LoggerInterface $logger,
    ): void {
        $approved = $drafts->findVersion($this->approvedVersionId);

        if (null === $approved || AssistantReleaseState::APPROVED !== $approved->release_state) {
            $logger->info('Assistant release ingestion monitor stopping: the approved row is gone or already live.', [
                'assistant_id' => $this->assistantId,
                'assistant_version_id' => $this->approvedVersionId,
            ]);

            return;
        }

        $unresolved = [];

        foreach ($attachments->forVersionRow($approved) as $attachment) {
            $status = $attachment->rag_status;

            if (null === $status) {
                // RAG off: not applicable. Still wait for the file copy so the
                // swap never publishes attachment rows without their blobs.
                if (!$this->blobExists($storage, $attachment)) {
                    $unresolved[] = $attachment->id;
                } elseif ($rag->enabled) {
                    $ingestion->ingestAttachment($attachment);
                    $unresolved[] = $attachment->id;
                }

                continue;
            }

            if (RagIngestionStatus::FAILED === $status) {
                // Permanent rejection surfaces as FAILED; the monitor keeps
                // re-queueing so a fixed server-side condition recovers.
                $ingestion->ingestAttachment($attachment);
                $unresolved[] = $attachment->id;

                continue;
            }

            if ($status->isActive()) {
                $unresolved[] = $attachment->id;
            }
            // ingested | skipped: resolved
        }

        if ([] === $unresolved) {
            $pipeline->swap($approved);

            return;
        }

        $this->release(self::POLL_DELAY_SECONDS);
    }

    private function blobExists(FileStorageService $storage, AssistantAttachment $attachment): bool
    {
        try {
            return null !== $storage->retrieve(StoredFileIdentifier::fromAssistantAttachment($attachment));
        } catch (\Throwable) {
            return false;
        }
    }
}
