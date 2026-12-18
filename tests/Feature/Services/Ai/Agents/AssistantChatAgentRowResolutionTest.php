<?php

declare(strict_types=1);

namespace Tests\Feature\Services\Ai\Agents;

use App\Models\Assistants\Assistant;
use App\Models\Assistants\AssistantVersion;
use App\Models\User;
use App\Services\Ai\Agents\Contracts\AgentInterface;
use App\Services\Ai\Agents\Implementations\Chat\ChatAgentFromLegacyRequestFactory;
use App\Services\Assistant\AgentToolRegistry;
use App\Services\Assistant\AssistantPromptComposer;
use App\Services\Assistant\AssistantRunComposer;
use App\Services\Assistant\Agents\AssistantChatAgentFactory;
use App\Services\Assistant\Contracts\AgentTool;
use App\Services\Assistant\Repositories\AssistantRepository;
use App\Services\Assistant\Values\AssistantReleaseStage;
use App\Services\Assistant\Values\AssistantReleaseState;
use App\Services\AssistantKnowledge\Values\RagDatasetId;
use App\Services\Rag\Config\RagConfig;
use Database\Factories\Assistants\AssistantFactory;
use Illuminate\Contracts\Auth\Factory as AuthFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\CoversNothing;
use Psr\Log\LoggerInterface;
use Tests\TestCase;

/**
 * Reports, as its transfer string, the row it was asked about and the
 * dataset a knowledge grant derives from it — the way `RagKnowledgeAgentTool`
 * does, without needing the RAG module switched on.
 */
final class RowProbeTool implements AgentTool
{
    public function key(): string
    {
        return 'row-probe';
    }

    public function isAvailable(AssistantVersion $version, ?User $actor = null): bool
    {
        return true;
    }

    public function toolTransferStrings(AssistantVersion $version, ?User $actor = null): array
    {
        return ['row-probe:' . RagDatasetId::forVersionRow(app(RagConfig::class), $version->assistant_id, $version->id)];
    }

    public function usageInstructions(AssistantVersion $version, ?User $actor = null): ?string
    {
        return null;
    }
}

/**
 * Which content row a chat request is composed from — the two keys of
 * `hawkiExtensions` (04-06), against real rows:
 *
 * - `assistant_handle` (every normal chat) resolves the **release** row and
 *   its dataset only, including while an approved row waits for its swap;
 * - `assistant_version` (the builder's test chat) resolves the **draft** row
 *   and its dataset, for the draft tier only.
 */
#[CoversNothing()]
class AssistantChatAgentRowResolutionTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;
    private Assistant $assistant;
    private AssistantVersion $release;
    private AssistantVersion $approved;
    private AssistantVersion $draft;

    protected function setUp(): void
    {
        parent::setUp();

        $this->owner = User::factory()->create();
        $this->assistant = Assistant::factory()
            ->released(AssistantReleaseStage::PRIVATE, [
                'model' => 'release-model',
                'allow_model_select' => false,
                'system_prompt' => 'RELEASE PROMPT',
                'temp' => 0.1,
            ])
            ->withDraft([
                'model' => 'draft-model',
                'allow_model_select' => false,
                'system_prompt' => 'DRAFT PROMPT',
                'temp' => 0.9,
            ])
            ->create(['creator_id' => $this->owner->id, 'handle' => 'row-tutor']);
        $this->release = $this->assistant->release()->first();
        $this->draft = $this->assistant->draft()->first();
        // A public release waiting for its swap: its content must never leak into live runs.
        $this->approved = AssistantFactory::createContentRow($this->assistant, AssistantReleaseState::APPROVED, AssistantReleaseStage::ORGANIZATIONAL, [
            'model' => 'approved-model',
            'system_prompt' => 'APPROVED PROMPT',
        ]);
    }

    /** The request the assistant factory hands to the chat factory, or `null` when it declined. */
    private function resolve(array $hawkiExtensions, ?User $actor = null): ?array
    {
        $this->actingAs($actor ?? $this->owner);

        $captured = null;
        $chatFactory = $this->createMock(ChatAgentFromLegacyRequestFactory::class);
        $chatFactory->method('createAgent')->willReturnCallback(
            function (mixed $request) use (&$captured): AgentInterface {
                $captured = $request;

                return $this->createStub(AgentInterface::class);
            }
        );

        // The real composer, with the probe standing in for the knowledge tool.
        $composer = new AssistantRunComposer(
            app(AssistantPromptComposer::class),
            (new AgentToolRegistry(app()))->declare('row-probe', RowProbeTool::class),
            app(LoggerInterface::class)
        );

        $factory = new AssistantChatAgentFactory(
            $chatFactory,
            app(AssistantRepository::class),
            $composer,
            app(AuthFactory::class),
            app(LoggerInterface::class)
        );

        $factory->createAgent([
            'payload' => [
                'model' => 'client-model',
                'messages' => [['role' => 'user', 'content' => ['text' => 'Hello']]],
                'hawkiExtensions' => $hawkiExtensions,
            ],
        ]);

        return $captured;
    }

    /** The probe's dataset string for a row: prefix + identity + row id. */
    private function datasetOf(AssistantVersion $row): string
    {
        return RagDatasetId::forVersionRow(app(RagConfig::class), $row->assistant_id, $row->id);
    }

    private static function systemText(array $request): string
    {
        foreach ($request['payload']['messages'] as $message) {
            if ('system' === $message['role']) {
                return $message['content']['text'];
            }
        }

        self::fail('No system message was composed.');
    }

    public function testAHandleComposesTheLiveRunFromTheReleaseRowOnly(): void
    {
        $request = $this->resolve(['assistant_handle' => 'row-tutor']);

        self::assertNotNull($request);
        self::assertSame('release-model', $request['payload']['model']);
        self::assertEqualsWithDelta(0.1, (float) $request['payload']['params']['temp'], 0.001);
        self::assertStringContainsString('RELEASE PROMPT', self::systemText($request));
        self::assertStringNotContainsString('DRAFT PROMPT', self::systemText($request));
        self::assertStringNotContainsString('APPROVED PROMPT', self::systemText($request));
        // The knowledge grant derives from the release row's dataset.
        self::assertContains('row-probe:' . $this->datasetOf($this->release), $request['payload']['tools']);
        self::assertNotContains('row-probe:' . $this->datasetOf($this->draft), $request['payload']['tools']);
        self::assertNotContains('row-probe:' . $this->datasetOf($this->approved), $request['payload']['tools']);
        // The key addressed the run; it does not travel on to the provider.
        self::assertArrayNotHasKey('hawkiExtensions', $request['payload']);
    }

    public function testALiveRunKeepsTheReleaseRowWhileAnApprovedRowWaitsForItsSwap(): void
    {
        self::assertSame(AssistantReleaseState::APPROVED, $this->approved->fresh()->release_state);

        $request = $this->resolve(['assistant_handle' => 'row-tutor']);

        self::assertSame('release-model', $request['payload']['model']);
        self::assertStringNotContainsString('APPROVED PROMPT', self::systemText($request));
    }

    public function testTheTestChatComposesFromTheDraftRowAndItsDataset(): void
    {
        // The builder sends the row id as the JSON:API resource id: a string.
        $request = $this->resolve(['assistant_version' => (string) $this->draft->id]);

        self::assertNotNull($request);
        self::assertSame('draft-model', $request['payload']['model']);
        self::assertEqualsWithDelta(0.9, (float) $request['payload']['params']['temp'], 0.001);
        self::assertStringContainsString('DRAFT PROMPT', self::systemText($request));
        self::assertStringNotContainsString('RELEASE PROMPT', self::systemText($request));
        self::assertContains('row-probe:' . $this->datasetOf($this->draft), $request['payload']['tools']);
        self::assertNotContains('row-probe:' . $this->datasetOf($this->release), $request['payload']['tools']);
    }

    public function testTheDraftKeyIsTheTestChatOnlyItNeverAddressesAnotherState(): void
    {
        self::assertNull($this->resolve(['assistant_version' => (string) $this->release->id]));
        self::assertNull($this->resolve(['assistant_version' => (string) $this->approved->id]));
    }

    public function testTheDraftKeyIsClosedToEveryoneOutsideTheDraftTier(): void
    {
        $stranger = User::factory()->create();

        self::assertNull($this->resolve(['assistant_version' => (string) $this->draft->id], $stranger));
    }

    public function testARequestCarryingBothKeysIsDeclined(): void
    {
        self::assertNull($this->resolve([
            'assistant_handle' => 'row-tutor',
            'assistant_version' => (string) $this->draft->id,
        ]));
    }

    // ── The request contract of the stream endpoint ─────────────────────────

    /** A minimal valid stream body; the validation under test runs before any agent is built. */
    private function streamBody(array $hawkiExtensions): array
    {
        return [
            'broadcast' => false,
            'threadIndex' => 0,
            'slug' => '',
            'payload' => [
                'model' => 'client-model',
                'stream' => true,
                'messages' => [['role' => 'user', 'content' => ['text' => 'Hello', 'attachments' => []]]],
                'hawkiExtensions' => $hawkiExtensions,
            ],
        ];
    }

    public function testAStreamRequestCarryingBothKeysIsRejected(): void
    {
        $this->actingAs($this->owner)
            ->postJson('/req/streamAI', $this->streamBody([
                'assistant_handle' => 'row-tutor',
                'assistant_version' => (string) $this->draft->id,
            ]))
            ->assertStatus(422);
    }

    public function testAStreamRequestIsRejectedForAnAssistantWithoutAReleaseRow(): void
    {
        $unreleased = Assistant::factory()->draftOnly()->create(['creator_id' => $this->owner->id, 'handle' => 'unreleased']);
        $draft = $unreleased->draft()->first();

        // By handle there is nothing to chat with yet…
        $response = $this->actingAs($this->owner)
            ->postJson('/req/streamAI', $this->streamBody(['assistant_handle' => 'unreleased']))
            ->assertStatus(422);
        self::assertStringContainsString('has not been released yet', (string) $response->getContent());

        // …while its author's test chat addresses the draft directly.
        $request = $this->resolve(['assistant_version' => (string) $draft->id]);
        self::assertNotNull($request);
    }

    public function testAStreamRequestIsRejectedForAnUnknownDraftRow(): void
    {
        $this->actingAs($this->owner)
            ->postJson('/req/streamAI', $this->streamBody(['assistant_version' => '999999']))
            ->assertStatus(422);
    }
}
