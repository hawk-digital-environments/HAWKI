<?php

declare(strict_types=1);

namespace Tests\Unit\Services\Storage;

use App\Services\Storage\FileStorageService;
use App\Services\Storage\Values\FileReference;
use App\Services\Storage\Values\StoredFileCategory;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\CoversClass;
use Tests\TestCase;

#[CoversClass(FileStorageService::class)]
class FileStorageCopyTest extends TestCase
{
    public function testCopyPreservesBlobMetaAndExtractsWithExplicitAndGeneratedUuid(): void
    {
        Storage::fake('local');

        $storage = app(FileStorageService::class);
        $source = $storage->store(
            FileReference::fromContent('notes.pdf', 'hello world', 'application/pdf'),
            StoredFileCategory::ASSISTANT,
        );
        self::assertNotNull($source);

        // Explicit target UUID
        $explicitUuid = Str::uuid()->toString();
        $copyId = $storage->copy($source->getIdentifier(), $explicitUuid);

        self::assertSame($explicitUuid, $copyId->uuid);
        self::assertSame(StoredFileCategory::ASSISTANT, $copyId->category);

        $retrieved = $storage->retrieve($copyId);
        self::assertNotNull($retrieved);
        self::assertSame('hello world', $retrieved->getContent());
        self::assertSame('notes.pdf', $retrieved->getOriginalFilename());

        // Generated target UUID
        $autoId = $storage->copy($source->getIdentifier());
        self::assertNotSame($source->getIdentifier()->uuid, $autoId->uuid);
        $autoRetrieved = $storage->retrieve($autoId);
        self::assertNotNull($autoRetrieved);
        self::assertSame('hello world', $autoRetrieved->getContent());
    }
}
