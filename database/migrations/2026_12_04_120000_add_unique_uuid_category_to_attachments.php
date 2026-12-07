<?php
declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Symfony\Component\Console\Output\ConsoleOutput;

/**
 * Every stored file belongs to exactly one message, enforced by the database.
 *
 * Creating a message used to link any known uuid again, so installations may contain several rows
 * for the same file. Those would make the index fail and are removed first.
 *
 * Survivor rule: the lowest `id` per file, because it is the original link.
 */
return new class extends Migration {
    private const string INDEX_NAME = 'attachments_uuid_category_unique';

    public function up(): void
    {
        $this->removeDuplicates();

        Schema::table('attachments', static function (Blueprint $table): void {
            $table->unique(['uuid', 'category'], self::INDEX_NAME);
        });
    }

    /**
     * Removed duplicates are not restored.
     */
    public function down(): void
    {
        Schema::table('attachments', static function (Blueprint $table): void {
            $table->dropUnique(self::INDEX_NAME);
        });
    }

    private function removeDuplicates(): void
    {
        $duplicates = DB::table('attachments')
            ->whereNotIn('id', static fn($query) => $query
                ->selectRaw('MIN(id)')->from('attachments')->groupBy('uuid', 'category'))
            ->orderBy('id')
            ->get(['id', 'uuid', 'category', 'attachable_type', 'attachable_id', 'user_id']);

        if ($duplicates->isEmpty()) {
            return;
        }

        // Not deleted through Eloquent: the model event would also delete the file the remaining row uses.
        foreach ($duplicates->pluck('id')->chunk(500) as $ids) {
            DB::table('attachments')->whereIn('id', $ids->all())->delete();
        }

        $output = app(ConsoleOutput::class);
        $output->writeln(sprintf(
            '<comment>WARNING: Removed %d duplicate attachment link(s). The files and their original links were kept, but the messages below no longer show the attachment:</comment>',
            $duplicates->count()
        ));
        foreach ($duplicates as $duplicate) {
            $output->writeln(sprintf(
                '  - attachment #%d (%s file %s) on %s #%d, linked by user #%d',
                $duplicate->id,
                $duplicate->category,
                $duplicate->uuid,
                class_basename($duplicate->attachable_type),
                $duplicate->attachable_id,
                $duplicate->user_id
            ));
        }
    }
};
