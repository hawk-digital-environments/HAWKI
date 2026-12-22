<?php

declare(strict_types=1);

namespace Tests\Unit\Services\AssistantKnowledge\Jobs;

use App\Models\Assistants\AssistantAttachment;
use App\Models\Assistants\AssistantVersion;
use App\Services\Assistant\AssistantReleasePipeline;
use App\Services\Assistant\Repositories\AssistantAttachmentRepository;
use App\Services\Assistant\Repositories\AssistantDraftRepository;
use App\Services\Assistant\Values\AssistantReleaseState;
use App\Services\AssistantKnowledge\Jobs\MonitorAssistantReleaseIngestion;
use App\Services\AssistantKnowledge\RagIngestionService;
use App\Services\AssistantKnowledge\Repositories\RagIngestionStateRepository;
use App\Services\Rag\Config\RagConfig;
use App\Services\Rag\Contracts\RagIngesterInterface;
use App\Services\Rag\Values\RagIngestionStatus;
use App\Services\Storage\FileStorageService;
use App\Services\Storage\Values\StoredFile;
use App\Services\System\Time\CarbonClockInterface;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Queue\Job;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Facades\Bus;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use Psr\Log\LoggerInterface;
use Tests\TestCase;

/**
 * The one rule that keeps a half-indexed release from going live: the swap
 * runs only once every file of the approved row is resolved — copied, and
 * ingested or skipped. Until then the monitor re-queues itself.
 */
#[CoversClass(MonitorAssistantReleaseIngestion::class)]
class MonitorAssistantReleaseIngestionTest extends TestCase
{
    private const ASSISTANT_ID = 10;
    private const APPROVED_ID = 77;
    private const POLL_DELAY = 10;

    private AssistantDraftRepository&MockObject $drafts;
    private AssistantAttachmentRepository&MockObject $attachments;
    private RagIngestionStateRepository&MockObject $ingestionState;
    private FileStorageService&MockObject $storage;
    private AssistantReleasePipeline&MockObject $pipeline;
    private Job&MockObject $job;

    private bool $ragEnabled = true;
    private bool $blobExists = true;

    private CarbonClockInterface&MockObject $clock;

    /** The monitor's idea of "now", in seconds since the epoch. */
    private int $now = 0;

    /** @var list<AssistantAttachment> */
    private array $rows = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->drafts = $this->createMock(AssistantDraftRepository::class);
        $this->attachments = $this->createMock(AssistantAttachmentRepository::class);
        $this->ingestionState = $this->createMock(RagIngestionStateRepository::class);
        Bus::fake();
        $this->storage = $this->createMock(FileStorageService::class);
        $this->pipeline = $this->createMock(AssistantReleasePipeline::class);
        $this->job = $this->createMock(Job::class);
        $this->clock = $this->createMock(CarbonClockInterface::class);
        $this->clock->method('now')->willReturnCallback(fn (): CarbonImmutable => CarbonImmutable::createFromTimestamp($this->now));

        // An attempt starts with a state write that carries no batch id yet.
        $this->ingestionState->method('updateState')->willReturnCallback(
            function (int $attachmentId, RagIngestionStatus $status, ?string $taskId = null, ?string $error = null, ?string $documentId = null, ?string $batchId = null): void {
                if (null === $batchId) {
                    $this->reingested[] = $attachmentId;
                }
            },
        );
    }

    private function attachment(int $id, ?RagIngestionStatus $status): AssistantAttachment
    {
        $attachment = new AssistantAttachment();
        $attachment->forceFill([
            'id' => $id,
            'assistant_version_id' => self::APPROVED_ID,
            'uuid' => 'file-' . $id,
            'name' => 'doc-' . $id . '.pdf',
            'rag_status' => $status,
        ]);
        $attachment->setRelation('assistantVersion', $this->approvedRow());

        return $attachment;
    }

    private function approvedRow(?AssistantReleaseState $state = AssistantReleaseState::APPROVED): ?AssistantVersion
    {
        if (null === $state) {
            return null;
        }

        $row = new AssistantVersion();
        $row->forceFill(['id' => self::APPROVED_ID, 'assistant_id' => self::ASSISTANT_ID, 'release_state' => $state]);

        return $row;
    }

    /** Runs one poll against the given row and files; resolves to the monitor. */
    private function poll(AssistantAttachment ...$files): MonitorAssistantReleaseIngestion
    {
        $this->rows = array_values($files);
        $monitor = new MonitorAssistantReleaseIngestion(self::ASSISTANT_ID, self::APPROVED_ID);
        $monitor->setJob($this->job);

        $this->monitor = $monitor;

        return $monitor;
    }

    private MonitorAssistantReleaseIngestion $monitor;

    /** @param callable(): void $expectations */
    private function handle(?AssistantVersion $approved, callable $expectations): void
    {
        $config = RagConfig::fromArray(['enabled' => $this->ragEnabled, 'datasetPrefix' => 'kb', 'queryToolName' => 'kb-search']);
        $this->drafts->method('findVersion')->with(self::APPROVED_ID)->willReturn($approved);
        $this->attachments->method('forVersionRow')->willReturn(new EloquentCollection($this->rows));
        $this->storage->method('retrieve')->willReturnCallback(fn (): ?StoredFile => $this->blobExists ? $this->createStub(StoredFile::class) : null);

        // The real ingestion service, on a faked ingester: a started ingestion
        // shows up as a state write for that attachment.
        $ingester = $this->createMock(RagIngesterInterface::class);
        $ingester->method('ensureDataset')->willReturn(true);
        $ingestion = new RagIngestionService($ingester, $this->ingestionState, $config, $this->createStub(LoggerInterface::class));

        $expectations();

        $this->monitor->handle(
            $this->drafts,
            $this->attachments,
            $ingestion,
            $config,
            $this->storage,
            $this->pipeline,
            $this->createStub(LoggerInterface::class),
            $this->clock,
        );
    }

    /** @var list<int> */
    private array $reingested = [];

    /** Expects the monitor to end this poll by re-queueing itself after the poll delay. */
    private function expectItWaits(): void
    {
        $this->pipeline->expects(static::never())->method('swap');
        $this->job->expects(static::once())->method('release')->with(self::POLL_DELAY);
    }

    /** Expects the swap — exactly once, on the approved row — and no further poll. */
    private function expectItSwaps(AssistantVersion $approved): void
    {
        $this->pipeline->expects(static::once())->method('swap')->with(static::identicalTo($approved));
        $this->job->expects(static::never())->method('release');
    }

    public function testItWaitsWhileAFileIsStillIngesting(): void
    {
        $approved = $this->approvedRow();
        $monitor = $this->poll(
            $this->attachment(1, RagIngestionStatus::INGESTED),
            $this->attachment(2, RagIngestionStatus::INGESTING),
        );

        $this->handle($approved, $this->expectItWaits(...));

        static::assertSame([], $this->reingested, 'an active ingestion is left alone');
    }

    public function testItWaitsForAFileThatHasNotStartedYet(): void
    {
        $approved = $this->approvedRow();
        $monitor = $this->poll(
            $this->attachment(1, RagIngestionStatus::SKIPPED),
            $this->attachment(2, RagIngestionStatus::PENDING),
        );

        $this->handle($approved, $this->expectItWaits(...));
    }

    public function testItSwapsOnceEveryFileIsResolved(): void
    {
        $approved = $this->approvedRow();
        $monitor = $this->poll(
            $this->attachment(1, RagIngestionStatus::INGESTED),
            $this->attachment(2, RagIngestionStatus::SKIPPED),
            $this->attachment(3, RagIngestionStatus::INGESTED),
        );

        $this->handle($approved, fn () => $this->expectItSwaps($approved));
    }

    public function testAFileWithoutKnowledgeSwapsStraightAway(): void
    {
        $approved = $this->approvedRow();
        $monitor = $this->poll();

        $this->handle($approved, fn () => $this->expectItSwaps($approved));
    }

    public function testItRequeuesAFailedFileAndKeepsWaiting(): void
    {
        $approved = $this->approvedRow();
        $failed = $this->attachment(2, RagIngestionStatus::FAILED);
        $monitor = $this->poll($this->attachment(1, RagIngestionStatus::INGESTED), $failed);

        $this->handle($approved, $this->expectItWaits(...));

        static::assertSame([2], array_unique($this->reingested), 'a failed file is retried, never skipped');
    }

    /** With RAG off a state left behind — failed, ingesting — is not applicable: nothing waits for it. */
    public function testWithoutRagItSwapsDespiteAStateLeftBehind(): void
    {
        $this->ragEnabled = false;
        $approved = $this->approvedRow();
        $this->poll(
            $this->attachment(1, RagIngestionStatus::FAILED),
            $this->attachment(2, RagIngestionStatus::INGESTING),
        );

        $this->handle($approved, fn () => $this->expectItSwaps($approved));

        static::assertSame([], $this->reingested, 'nothing is ingested while RAG is off');
    }

    /** A failed file is retried at once, then only once each delay has passed: 30 s, 60 s, … */
    public function testItBacksOffBetweenTheRetriesOfAFailedFile(): void
    {
        $approved = $this->approvedRow();
        $this->poll($this->attachment(2, RagIngestionStatus::FAILED));

        $this->pipeline->expects(static::never())->method('swap');
        $this->job->expects(static::exactly(5))->method('release')->with(self::POLL_DELAY);

        foreach ([0, 10, 31, 61, 92] as $this->now) {
            $this->handle($approved, static function (): void {});
        }

        static::assertSame([2, 2, 2], $this->reingested, 'retried at 0 s, after the 30 s delay, after the 60 s delay');
    }

    /** With RAG off a file has no ingestion state; what is waited for is its copy. */
    public function testWithoutRagItWaitsUntilTheFileIsCopied(): void
    {
        $this->ragEnabled = false;
        $this->blobExists = false;
        $approved = $this->approvedRow();
        $monitor = $this->poll($this->attachment(1, null));
        $this->handle($approved, $this->expectItWaits(...));
        static::assertSame([], $this->reingested, 'nothing is ingested while RAG is off');
    }

    public function testWithoutRagItSwapsOnceTheFileIsCopied(): void
    {
        $this->ragEnabled = false;
        $approved = $this->approvedRow();
        $monitor = $this->poll($this->attachment(1, null));
        $this->handle($approved, fn () => $this->expectItSwaps($approved));
        static::assertSame([], $this->reingested);
    }

    /** With RAG on, a copied file starts its ingestion from here — and is waited for. */
    public function testWithRagOnItStartsTheIngestionOnceTheFileIsCopied(): void
    {
        $approved = $this->approvedRow();
        $monitor = $this->poll($this->attachment(1, null));
        $this->handle($approved, $this->expectItWaits(...));
        static::assertSame([1], array_unique($this->reingested));
    }

    public function testWithRagOnItWaitsForTheCopyBeforeIngesting(): void
    {
        $this->blobExists = false;
        $approved = $this->approvedRow();
        $monitor = $this->poll($this->attachment(1, null));
        $this->handle($approved, $this->expectItWaits(...));
        static::assertSame([], $this->reingested, 'a file is never ingested before its blob exists');
    }

    /** Nothing to swap once the approved row is gone or already live — e.g. after an abort. */
    #[DataProvider('staleRows')]
    public function testItStopsWhenThereIsNoApprovedRowLeft(?AssistantReleaseState $state): void
    {
        $monitor = $this->poll($this->attachment(1, RagIngestionStatus::INGESTED));

        $this->handle(
            $this->approvedRow($state),
            function (): void {
                $this->pipeline->expects(static::never())->method('swap');
                $this->job->expects(static::never())->method('release');
            }
        );
    }

    public static function staleRows(): array
    {
        return [
            'row gone' => [null],
            'row already live' => [AssistantReleaseState::RELEASE],
        ];
    }
}
