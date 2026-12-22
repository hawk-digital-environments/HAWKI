<?php

declare(strict_types=1);

namespace Tests\Feature\Database;

use App\Models\Assistants\Assistant;
use App\Services\Assistant\Values\AssistantReleaseStage;
use App\Services\Assistant\Values\AssistantReleaseState;
use Database\Factories\Assistants\AssistantFactory;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * The row invariant the whole design rests on: at most one content row per
 * state per identity (`assistant_versions_assistant_id_release_state_unique`).
 * The database itself enforces it — a second draft, approved or release row
 * fails loudly, whatever path tries to insert it.
 */
#[CoversNothing()]
class AssistantRowInvariantTest extends TestCase
{
    use RefreshDatabase;

    /** One existing row per state, each clashing with a second of its kind. */
    public static function states(): array
    {
        return [
            'draft' => [AssistantReleaseState::DRAFT, AssistantReleaseStage::DRAFT],
            'approved' => [AssistantReleaseState::APPROVED, AssistantReleaseStage::ORGANIZATIONAL],
            'release' => [AssistantReleaseState::RELEASE, AssistantReleaseStage::PRIVATE],
        ];
    }

    #[DataProvider('states')]
    public function testASecondRowOfTheSameStateIsRejectedByTheDatabase(AssistantReleaseState $state, AssistantReleaseStage $stage): void
    {
        $assistant = Assistant::factory()->bare()->create();
        AssistantFactory::createContentRow($assistant, $state, $stage);

        try {
            AssistantFactory::createContentRow($assistant, $state, $stage);
        } catch (QueryException $exception) {
            // SQLite names the columns, MySQL the index; both name the state column.
            self::assertStringContainsString('release_state', $exception->getMessage());

            return;
        }

        self::fail('A second ' . $state->value . ' row was inserted.');
    }

    public function testOneRowOfEachStateCoexists(): void
    {
        $assistant = Assistant::factory()->bare()->create();

        foreach (self::states() as [$state, $stage]) {
            AssistantFactory::createContentRow($assistant, $state, $stage);
        }

        self::assertSame(3, $assistant->assistantVersions()->count());
    }
}
