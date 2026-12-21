<?php

declare(strict_types=1);

namespace App\Services\AssistantKnowledge\Values;

use App\Services\Rag\Config\RagConfig;

/**
 * The names of an assistant's RAG datasets on the server.
 */
final class RagDatasetId
{
    /**
     * The dataset of one content row: every row has its own, so a draft's
     * files and a live release's copies are indexed apart from each other.
     */
    public static function forVersionRow(RagConfig $config, int $assistantId, int $versionRowId): string
    {
        return $config->datasetPrefix . $assistantId . '-' . $versionRowId;
    }

    /**
     * The dataset an assistant had before content rows existed — one per
     * assistant. Nothing writes to it any more; only the post-upgrade
     * cleanup names it.
     */
    public static function forAssistant(RagConfig $config, int $assistantId): string
    {
        return $config->datasetPrefix . $assistantId;
    }
}
