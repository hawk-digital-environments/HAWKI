<?php

declare(strict_types=1);

namespace Tests\Feature\Console\Commands;

use App\Console\Commands\Assistants\RequeueAssistantRagIngestion;
use App\Models\Assistants\Assistant;
use App\Services\Assistant\Values\AssistantReleaseStage;
use App\Services\Assistant\Values\AssistantReleaseState;
use App\Services\Rag\Contracts\RagIngesterInterface;
use App\Services\Rag\Values\RagDatasetRemoval;
use App\Services\Rag\Values\RagIngestionStatus;
use Database\Factories\Assistants\AssistantFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Mockery\MockInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use Tests\TestCase;

/**
 * The post-upgrade run in two halves: re-queue what the transform left
 * un-ingested, and drop the datasets the assistants had before content rows
 * — unless `--without-cleanup` holds them back.
 */
#[CoversClass(RequeueAssistantRagIngestion::class)]
class RequeueAssistantRagIngestionTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Bus::fake();
    }

    public function testItDoesNothingWhileRagIsDisabled(): void
    {
        config(['rag.enabled' => false]);
        Assistant::factory()->bare()->create();

        $this->mock(RagIngesterInterface::class)->shouldReceive('deleteDataset')->never();

        $this->artisan('hawki:assistants:requeue-rag')
            ->expectsOutput('RAG is disabled — nothing to re-queue.')
            ->doesntExpectOutputToContain('pre-upgrade')
            ->assertSuccessful();
    }

    public function testItRemovesThePreUpgradeDatasetOfEveryAssistant(): void
    {
        $assistants = Assistant::factory()->bare()->count(3)->create();
        $first = $assistants->first();
        $asked = [];

        $this->enableRagAskingThrough($asked, static fn (string $datasetId): RagDatasetRemoval => "assistant_{$first->id}" === $datasetId
            ? RagDatasetRemoval::DELETED
            : RagDatasetRemoval::ABSENT);

        $this->artisan('hawki:assistants:requeue-rag')
            ->expectsOutput('Re-queued RAG ingestion for 0 attachment(s).')
            ->expectsOutput('Removed 1 pre-upgrade RAG dataset(s); 2 were already gone.')
            ->doesntExpectOutputToContain('could not be removed')
            ->assertSuccessful();

        self::assertSame(
            $assistants->map(static fn (Assistant $assistant): string => 'assistant_' . $assistant->id)->sort()->values()->all(),
            collect($asked)->sort()->values()->all(),
        );
    }

    public function testItReQueuesFilesWithoutIngestionState(): void
    {
        $asked = [];
        $this->enableRagAskingThrough($asked, static fn (): RagDatasetRemoval => RagDatasetRemoval::ABSENT);

        $assistant = Assistant::factory()->bare()->create();
        $row = AssistantFactory::createContentRow($assistant, AssistantReleaseState::DRAFT, AssistantReleaseStage::DRAFT);
        $row->assistantAttachments()->create([
            'user_id' => $assistant->creator_id, 'uuid' => 'file-without-state', 'name' => 'a.pdf', 'type' => 'document', 'mime' => 'application/pdf',
        ]);

        $this->artisan('hawki:assistants:requeue-rag')
            ->expectsOutput('Re-queued RAG ingestion for 1 attachment(s).')
            ->assertSuccessful();

        self::assertSame(RagIngestionStatus::PENDING, $row->assistantAttachments()->first()->rag_status);
    }

    public function testItLeavesTheFilesOfAReleaseInPreparationAlone(): void
    {
        $asked = [];
        $this->enableRagAskingThrough($asked, static fn (): RagDatasetRemoval => RagDatasetRemoval::ABSENT);

        $assistant = Assistant::factory()->bare()->create();
        $approved = AssistantFactory::createContentRow($assistant, AssistantReleaseState::APPROVED, AssistantReleaseStage::ORGANIZATIONAL);
        $approved->assistantAttachments()->create([
            'user_id' => $assistant->creator_id, 'uuid' => 'copy-pending', 'name' => 'a.pdf', 'type' => 'document', 'mime' => 'application/pdf',
        ]);

        // A repeat while the copies are still pending: the monitor ingests these files once their blobs exist.
        $this->artisan('hawki:assistants:requeue-rag', ['--without-cleanup' => true])
            ->expectsOutput('Re-queued RAG ingestion for 0 attachment(s).')
            ->assertSuccessful();

        self::assertNull($approved->assistantAttachments()->first()->rag_status);
    }

    public function testItKeepsThePreUpgradeDatasetsWhenAskedTo(): void
    {
        config(['rag.enabled' => true, 'rag.dataset_prefix' => 'assistant_', 'rag.driver' => 'hawki_rag']);
        Assistant::factory()->bare()->create();

        $this->mock(RagIngesterInterface::class)->shouldReceive('deleteDataset')->never();

        $this->artisan('hawki:assistants:requeue-rag', ['--without-cleanup' => true])
            ->expectsOutput('The pre-upgrade RAG datasets are kept (--without-cleanup).')
            ->doesntExpectOutputToContain('Removed')
            ->assertSuccessful();
    }

    public function testItNamesTheDatasetsTheServerRefusedToRemoveAndStillSucceeds(): void
    {
        $assistants = Assistant::factory()->bare()->count(2)->create();
        $refused = $assistants->last();
        $asked = [];

        $this->enableRagAskingThrough($asked, static fn (string $datasetId): RagDatasetRemoval => "assistant_{$refused->id}" === $datasetId
            ? RagDatasetRemoval::REFUSED
            : RagDatasetRemoval::DELETED);

        $this->artisan('hawki:assistants:requeue-rag')
            ->expectsOutput('Removed 1 pre-upgrade RAG dataset(s); 0 were already gone.')
            ->expectsOutput("1 pre-upgrade RAG dataset(s) could not be removed (assistant ids: {$refused->id}). Rerun the command later.")
            ->assertSuccessful();

        self::assertSame(
            $assistants->map(static fn (Assistant $assistant): string => 'assistant_' . $assistant->id)->sort()->values()->all(),
            collect($asked)->sort()->values()->all(),
        );
    }

    /**
     * Switches RAG on with an ingester that records every dataset it is
     * asked to remove in `$asked` and answers through the callback.
     *
     * @param list<string> $asked
     * @param callable(string): RagDatasetRemoval $answer
     */
    private function enableRagAskingThrough(array &$asked, callable $answer): void
    {
        config(['rag.enabled' => true, 'rag.dataset_prefix' => 'assistant_', 'rag.driver' => 'hawki_rag']);

        $this->mock(RagIngesterInterface::class, static function (MockInterface $mock) use (&$asked, $answer): void {
            $mock->shouldReceive('ensureDataset')->andReturnTrue();
            $mock->shouldReceive('deleteDataset')->andReturnUsing(static function (string $datasetId) use (&$asked, $answer): RagDatasetRemoval {
                $asked[] = $datasetId;

                return $answer($datasetId);
            });
        });
    }
}
