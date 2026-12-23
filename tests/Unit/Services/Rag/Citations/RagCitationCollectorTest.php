<?php

declare(strict_types=1);

namespace Tests\Unit\Services\Rag\Citations;

use App\Services\Rag\Citations\RagCitationCollector;
use App\Services\Rag\Citations\RagDocumentCitation;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(RagCitationCollector::class)]
class RagCitationCollectorTest extends TestCase
{
    public function testAssignsCiteIdsInFirstSeenOrder(): void
    {
        $collector = (new RagCitationCollector())->useCiteIdTag('AB12');

        static::assertSame('AB12D1', $collector->citeIdFor('attachments:uuid-1'));
        static::assertSame('AB12D2', $collector->citeIdFor('documents:adoc-7'));
        static::assertSame('AB12D1', $collector->citeIdFor('attachments:uuid-1'));
    }

    public function testPrefixesCiteIdsWithARandomRunTag(): void
    {
        $collector = new RagCitationCollector();

        $first = $collector->citeIdFor('attachments:uuid-1');
        $second = $collector->citeIdFor('attachments:uuid-2');

        static::assertMatchesRegularExpression('/^[0-9A-HJKMNP-TV-Z]{4}D1$/', $first);
        static::assertSame(substr($first, 0, -2) . 'D2', $second);
    }

    public function testCiteIdsAndCitationsResetOnDrain(): void
    {
        // I and L never occur in a drawn tag, so a surviving id would show it.
        $collector = (new RagCitationCollector())->useCiteIdTag('IL1');

        static::assertSame('IL1D1', $collector->citeIdFor('attachments:uuid-1'));
        $collector->collect('attachments:uuid-1', new RagDocumentCitation(url: '', title: 'A.pdf'));

        $citations = $collector->drain();
        static::assertCount(1, $citations);
        static::assertSame([], $collector->drain());

        // Numbering restarts and the tag is forgotten — a new run draws its own.
        static::assertMatchesRegularExpression('/^[0-9A-HJKMNP-TV-Z]{4}D1$/', $collector->citeIdFor('attachments:uuid-2'));
    }

    public function testSearchToolCallCountingResetsWithDrain(): void
    {
        $collector = new RagCitationCollector();

        static::assertSame(1, $collector->recordSearchToolCall());
        static::assertSame(2, $collector->recordSearchToolCall());

        $collector->drain();

        static::assertSame(1, $collector->recordSearchToolCall());
    }

    public function testToolRoundLimitRoundTripsAndResetsWithDrain(): void
    {
        $collector = new RagCitationCollector();

        static::assertSame(0, $collector->toolRoundLimit());

        $collector->setToolRoundLimit(5);
        static::assertSame(5, $collector->toolRoundLimit());

        $collector->drain();
        static::assertSame(0, $collector->toolRoundLimit());
    }

    public function testCitationsCarryTheirCiteId(): void
    {
        $collector = (new RagCitationCollector())->useCiteIdTag('AB12');

        $citeId = $collector->citeIdFor('attachments:uuid-1');
        $collector->collect('attachments:uuid-1', new RagDocumentCitation(url: 'https://proxy/doc', title: 'A.pdf', citeId: $citeId));

        $citations = $collector->drain();

        static::assertSame('AB12D1', $citations[0]->citeId);
        static::assertSame('AB12D1', $citations[0]->toArray()['citeId']);
        static::assertTrue($citations[0]->toArray()['document']);
    }
}
