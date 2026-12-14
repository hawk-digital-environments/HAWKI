<?php

declare(strict_types=1);

namespace App\Services\AssistantKnowledge\Values;

use App\Services\Rag\Config\RagConfig;

final class RagDatasetId
{
    public static function forVersionRow(RagConfig $config, int $assistantId, int $versionRowId): string
    {
        return $config->datasetPrefix . $assistantId . '-' . $versionRowId;
    }
}
