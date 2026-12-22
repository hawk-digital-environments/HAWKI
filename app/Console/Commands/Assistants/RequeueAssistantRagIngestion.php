<?php

declare(strict_types=1);

namespace App\Console\Commands\Assistants;

use App\Services\Assistant\Repositories\AssistantAttachmentRepository;
use App\Services\Assistant\Repositories\AssistantRepository;
use App\Services\AssistantKnowledge\RagIngestionService;
use App\Services\Rag\Config\RagConfig;
use App\Services\Rag\Values\RagDatasetRemoval;
use Illuminate\Console\Command;

/**
 * Post-upgrade helper for the identity/content transform, which resets the
 * rag_* columns of every knowledge file: re-queues their RAG ingestion, then
 * removes the datasets the assistants had before content rows existed (one
 * per assistant, with no code addressing them any more). A no-op while RAG
 * is disabled.
 *
 * Safe to repeat: a second run re-queues nothing and finds every removed
 * dataset already gone — and a repeat while a release is in preparation is
 * harmless: the prepared row's files are the ingestion monitor's. Run it with
 * `--without-cleanup` first to keep the old datasets until the upgrade is
 * proven, and plain once it is.
 */
class RequeueAssistantRagIngestion extends Command
{
    protected $signature = 'hawki:assistants:requeue-rag {--without-cleanup : Keep the pre-upgrade RAG datasets on the server}';

    protected $description = 'Post-upgrade: re-queue RAG ingestion for knowledge files without ingestion state, then remove the pre-upgrade RAG datasets';

    public function handle(
        RagConfig $rag,
        RagIngestionService $ingestion,
        AssistantAttachmentRepository $attachments,
        AssistantRepository $assistants,
    ): int {
        if (!$rag->enabled) {
            $this->info('RAG is disabled — nothing to re-queue.');

            return self::SUCCESS;
        }

        $count = 0;

        $attachments->eachWithoutIngestionState(static function ($attachments) use ($ingestion, &$count): void {
            foreach ($attachments as $attachment) {
                $ingestion->ingestAttachment($attachment);
                ++$count;
            }
        });

        $this->info("Re-queued RAG ingestion for {$count} attachment(s).");

        if ($this->option('without-cleanup')) {
            $this->info('The pre-upgrade RAG datasets are kept (--without-cleanup).');

            return self::SUCCESS;
        }

        $this->removeLegacyDatasets($ingestion, $assistants);

        return self::SUCCESS;
    }

    /**
     * Every assistant is asked, not only those that still own knowledge
     * files: the migration forgot which ones were ever ingested, and a
     * dataset the server does not have costs one request. A refusal is
     * reported and left for a rerun, never fatal.
     */
    private function removeLegacyDatasets(RagIngestionService $ingestion, AssistantRepository $assistants): void
    {
        $removed = 0;
        $absent = 0;
        $refused = [];

        foreach ($assistants->findAllLazy()->pluck('id') as $assistantId) {
            $outcome = $ingestion->removeLegacyDataset((int) $assistantId);

            if (RagDatasetRemoval::DELETED === $outcome) {
                ++$removed;
            } elseif (RagDatasetRemoval::ABSENT === $outcome) {
                ++$absent;
            } else {
                $refused[] = $assistantId;
            }
        }

        $this->info("Removed {$removed} pre-upgrade RAG dataset(s); {$absent} were already gone.");

        if ([] !== $refused) {
            $this->warn(
                \sprintf(
                    '%d pre-upgrade RAG dataset(s) could not be removed (assistant ids: %s). Rerun the command later.',
                    \count($refused),
                    implode(', ', $refused),
                ),
            );
        }
    }
}
