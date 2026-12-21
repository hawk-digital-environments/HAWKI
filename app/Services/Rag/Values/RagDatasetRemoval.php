<?php

declare(strict_types=1);

namespace App\Services\Rag\Values;

/**
 * Outcome of removing a dataset from the RAG server: a dataset that is
 * already gone is a different answer than one the server refused to remove
 * and may still hold.
 */
enum RagDatasetRemoval
{
    /** The server removed the dataset or started its cleanup. */
    case DELETED;

    /** The server has no dataset by that name. */
    case ABSENT;

    /** The server refused, or could not be reached; the dataset may still exist. */
    case REFUSED;
}
