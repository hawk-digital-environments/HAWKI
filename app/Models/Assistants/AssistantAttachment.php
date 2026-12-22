<?php

declare(strict_types=1);

namespace App\Models\Assistants;

use App\Models\User;
use App\Services\Assistant\Events\AssistantAttachmentDeletingEvent;
use App\Services\Rag\Values\RagIngestionStatus;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property AssistantVersion                $assistantVersion
 * @property int                             $assistant_version_id
 * @property null|\Illuminate\Support\Carbon $created_at
 * @property int                            $id
 * @property string                         $mime
 * @property string                         $name
 * @property null|string                    $rag_batch_id
 * @property null|string                    $rag_document_id backend-assigned RAG handle: `adoc_*` (file ingestion) or `source_*` (text ingestion)
 * @property null|string                    $rag_error technical ingestion failure detail — never shown to users
 * @property null|RagIngestionStatus        $rag_status
 * @property null|string                    $rag_user_error frontend translation key (`rag.ingestion.*`) of the user-facing failure reason
 * @property string                         $type
 * @property null|\Illuminate\Support\Carbon $updated_at
 * @property string                         $uuid
 */
#[Table('assistant_attachments')]
class AssistantAttachment extends Model
{
    protected $dispatchesEvents = [
        'deleting' => AssistantAttachmentDeletingEvent::class,
    ];

    protected $fillable = [
        'uuid',
        'name',
        'type',
        'mime',
        'user_id',
    ];

    /**
     * @return BelongsTo<AssistantVersion, $this>
     */
    public function assistantVersion(): BelongsTo
    {
        return $this->belongsTo(AssistantVersion::class, 'assistant_version_id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    protected function casts(): array
    {
        return [
            'rag_status' => RagIngestionStatus::class,
            'rag_ingested_at' => 'datetime',
        ];
    }
}
