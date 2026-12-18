<?php

declare(strict_types=1);

namespace App\Console\Commands\Assistants;

use App\Models\Assistants\AssistantAttachment;
use App\Services\AssistantKnowledge\RagIngestionService;
use App\Services\Rag\Config\RagConfig;
use Illuminate\Console\Command;

/**
 * One-shot upgrade helper: re-queues RAG ingestion for every content-row
 * attachment without ingestion state (the identity/content transform
 * migration resets the rag_* columns). A no-op while RAG is disabled.
 */
class RequeueAssistantRagIngestion extends Command
{
    protected $signature = 'hawki:assistants:requeue-rag';

    protected $description = 'Re-queue RAG ingestion for assistant attachments without ingestion state (post-upgrade)';

    public function handle(RagConfig $rag, RagIngestionService $ingestion): int
    {
        if (!$rag->enabled) {
            $this->info('RAG is disabled — nothing to re-queue.');

            return self::SUCCESS;
        }

        $count = 0;

        AssistantAttachment::query()
            ->whereNull('rag_status')
            ->with('assistantVersion')
            ->chunkById(200, static function ($attachments) use ($ingestion, &$count): void {
                foreach ($attachments as $attachment) {
                    $ingestion->ingestAttachment($attachment);
                    ++$count;
                }
            });

        $this->info("Re-queued RAG ingestion for {$count} attachment(s).");

        return self::SUCCESS;
    }
}
