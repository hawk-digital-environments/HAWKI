<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Assistants\Assistant;
use App\Services\Assistant\Values\AssistantReleaseStage;
use App\Services\Assistant\Values\AssistantReleaseState;
use Database\Factories\Assistants\AssistantFactory;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\CoversNothing;
use Tests\TestCase;

#[CoversNothing]
class AssistantVersionInvariantTest extends TestCase
{
    use RefreshDatabase;

    public function testDuplicateDraftRowFailsLoudly(): void
    {
        $assistant = Assistant::factory()->draftOnly()->create();

        $this->expectException(QueryException::class);

        AssistantFactory::createContentRow(
            $assistant,
            AssistantReleaseState::DRAFT,
            AssistantReleaseStage::DRAFT,
        );
    }

    public function testDuplicateReleaseRowFailsLoudly(): void
    {
        $assistant = Assistant::factory()->released(AssistantReleaseStage::PRIVATE)->create();

        $this->expectException(QueryException::class);

        AssistantFactory::createContentRow(
            $assistant,
            AssistantReleaseState::RELEASE,
            AssistantReleaseStage::PRIVATE,
        );
    }

    public function testDraftApprovedAndReleaseRowsCanShareRollingVersionCounter(): void
    {
        $assistant = Assistant::factory()->bare()->create();

        $draft = AssistantFactory::createContentRow(
            $assistant,
            AssistantReleaseState::DRAFT,
            AssistantReleaseStage::DRAFT,
            ['version' => 4],
        );
        $approved = AssistantFactory::createContentRow(
            $assistant,
            AssistantReleaseState::APPROVED,
            AssistantReleaseStage::ORGANIZATIONAL,
            ['version' => 4],
        );
        $release = AssistantFactory::createContentRow(
            $assistant,
            AssistantReleaseState::RELEASE,
            AssistantReleaseStage::ORGANIZATIONAL,
            ['version' => 4],
        );

        self::assertSame(4, $draft->version);
        self::assertSame(4, $approved->version);
        self::assertSame(4, $release->version);
        self::assertSame(3, $assistant->assistantVersions()->count());
    }
}
