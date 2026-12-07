<?php

declare(strict_types=1);

namespace Tests\Feature\Chat;

use App\Models\AiConvMsg;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\CoversNothing;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Output\ConsoleOutput;
use Tests\TestCase;

#[CoversNothing]
class AttachmentUniqueIndexMigrationTest extends TestCase
{
    private BufferedOutput $output;

    protected function setUp(): void
    {
        parent::setUp();

        // Schema changes would implicitly commit on the real database.
        config()->set('database.default', 'sqlite');
        config()->set('database.connections.sqlite.database', ':memory:');
        config()->set('database.connections.sqlite.foreign_key_constraints', false);
        DB::purge('sqlite');

        $this->output = new BufferedOutput();
        $this->app->instance(ConsoleOutput::class, $this->output);

        $this->migration('2025_06_20_120606_attachments.php')->up();
    }

    public function testItKeepsTheOriginalLinkAndWarnsAboutRemovedDuplicates(): void
    {
        $this->insertAttachment(1, 'file-a', 'private');
        $this->insertAttachment(2, 'file-a', 'private');
        $this->insertAttachment(3, 'file-a', 'group');
        $this->insertAttachment(4, 'file-b', 'private');
        $this->insertAttachment(5, 'file-a', 'private');

        $this->runMigration();

        self::assertSame([1, 3, 4], DB::table('attachments')->orderBy('id')->pluck('id')->all());

        $warning = $this->output->fetch();
        self::assertStringContainsString('WARNING: Removed 2 duplicate attachment link(s)', $warning);
        self::assertStringContainsString('attachment #2 (private file file-a) on AiConvMsg #2', $warning);
        self::assertStringContainsString('attachment #5 ', $warning);
    }

    public function testItIsSilentWithoutDuplicates(): void
    {
        $this->insertAttachment(1, 'file-a', 'private');

        $this->runMigration();

        self::assertSame(1, DB::table('attachments')->count());
        self::assertSame('', $this->output->fetch());
    }

    public function testTheSameFileCannotBeLinkedTwiceAfterwards(): void
    {
        $this->runMigration();
        $this->insertAttachment(1, 'file-a', 'private');

        $this->expectException(UniqueConstraintViolationException::class);
        $this->insertAttachment(2, 'file-a', 'private');
    }

    private function runMigration(): void
    {
        $this->migration('2026_12_04_120000_add_unique_uuid_category_to_attachments.php')->up();
    }

    private function migration(string $file): Migration
    {
        return require database_path('migrations/' . $file);
    }

    private function insertAttachment(int $id, string $uuid, string $category): void
    {
        DB::table('attachments')->insert([
            'id' => $id,
            'attachable_type' => AiConvMsg::class,
            'attachable_id' => $id,
            'user_id' => 1,
            'uuid' => $uuid,
            'name' => 'file.jpg',
            'category' => $category,
            'type' => 'image',
            'mime' => 'image/jpeg',
        ]);
    }
}
