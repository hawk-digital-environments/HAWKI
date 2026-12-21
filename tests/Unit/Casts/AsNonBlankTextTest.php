<?php

declare(strict_types=1);

namespace Tests\Unit\Casts;

use App\Casts\AsNonBlankText;
use Illuminate\Database\Eloquent\Model;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

#[CoversClass(AsNonBlankText::class)]
final class AsNonBlankTextTest extends TestCase
{
    /**
     * @return iterable<string, array{mixed, mixed}>
     */
    public static function storedValueProvider(): iterable
    {
        yield 'null stays null' => [null, null];
        yield 'empty string is no text' => ['', null];
        yield 'whitespace only is no text' => ["   \n", null];
        yield 'a non-string is no text' => [0, null];
        yield 'text is stored as written' => ['  Heads up  ', '  Heads up  '];
    }

    #[DataProvider('storedValueProvider')]
    public function testItStoresBlankTextAsNull(mixed $given, mixed $stored): void
    {
        $model = $this->model();
        $model->note = $given;

        self::assertSame($stored, $model->getAttributes()['note']);
    }

    public function testItReadsTheStoredTextUnchanged(): void
    {
        $model = $this->model();

        $model->note = '  Heads up  ';

        self::assertSame('  Heads up  ', $model->note);
    }

    private function model(): Model
    {
        return new class() extends Model {
            protected $casts = ['note' => AsNonBlankText::class];
        };
    }
}
