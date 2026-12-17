<?php

declare(strict_types=1);

namespace Tests\Unit\Services\Storage\Utils;

use App\Services\FileConverter\Interfaces\FileConverterInterface;
use App\Services\Storage\Utils\ContentExtractor;
use App\Services\Storage\Values\FileCollection;
use App\Services\Storage\Values\FileReference;
use App\Services\Storage\Values\FileType;
use App\Services\Storage\Values\PlainTextLanguageType;
use App\Services\Storage\Values\StoredFileCategory;
use App\Services\Storage\Values\StoredFileExtract;
use App\Services\Storage\Values\StoredFileIdentifier;
use PHPUnit\Framework\Attributes\CoversClass;
use Psr\Log\LoggerInterface;
use Symfony\Component\Filesystem\Path;
use Tests\Concerns\FilesystemMockingTrait;
use Tests\Concerns\TempFileTrait;
use Tests\TestCase;

#[CoversClass(ContentExtractor::class)]
class ContentExtractorTest extends TestCase
{
    use FilesystemMockingTrait;
    use TempFileTrait;

    /**
     * A PNG header that every libmagic version detects as image/png by its magic bytes alone,
     * while the NUL bytes of the IHDR chunk length make it fail the plain-text content checks.
     */
    private const string PNG_CONTENT = "\x89PNG\r\n\x1a\n\x00\x00\x00\x0DIHDR";

    private ContentExtractor $sut;

    protected function setUp(): void
    {
        parent::setUp();
        $this->sut = new ContentExtractor(
            $this->createStub(FileConverterInterface::class),
            $this->createStub(LoggerInterface::class),
        );
    }

    // =========================================================================
    // Construction
    // =========================================================================

    public function testItConstructs(): void
    {
        static::assertInstanceOf(ContentExtractor::class, $this->sut);
    }

    // =========================================================================
    // getExtracts — extraction disabled
    // =========================================================================

    public function testItReturnsAnEmptyCollectionWithoutExtractionWhenExtractContentIsDisabled(): void
    {
        $converter = $this->createMock(FileConverterInterface::class);
        $converter->expects(static::never())->method('isAvailable');

        $sut = new ContentExtractor($converter, $this->createStub(LoggerInterface::class));

        $result = $sut->getExtracts(
            storageDiskFilePath: $this->makeStorageDiskFilePath(),
            file: FileReference::fromDisk($this->makeTempFile(self::PNG_CONTENT, '.png'), 'image.png'),
            filesystem: $this->stubFilesystem(),
            extractContent: false,
        );

        static::assertInstanceOf(FileCollection::class, $result);
        static::assertCount(0, $result);
    }

    // =========================================================================
    // getExtracts — plain text files bypass the converter
    // =========================================================================

    public function testItReturnsAPlainTextExtractWithoutInvokingTheConverter(): void
    {
        $converter = $this->createMock(FileConverterInterface::class);
        $converter->expects(static::never())->method('isAvailable');

        $sut = new ContentExtractor($converter, $this->createStub(LoggerInterface::class));

        $result = $sut->getExtracts(
            storageDiskFilePath: $this->makeStorageDiskFilePath(),
            file: FileReference::fromDisk($this->makeTempFile("Hello World\nsecond line", '.txt'), 'notes.txt'),
            filesystem: $this->stubFilesystem(),
        );

        static::assertCount(1, $result);

        $extract = $result->getFirst();
        static::assertInstanceOf(StoredFileExtract::class, $extract);
        static::assertSame(FileType::PLAIN_TEXT, $extract->getFileType());
        static::assertSame(PlainTextLanguageType::TEXT, $extract->getPlainTextLanguageType());
    }

    // =========================================================================
    // getExtracts — converter unavailable
    // =========================================================================

    public function testItReturnsNullWhenTheConverterIsNotAvailable(): void
    {
        $converter = $this->createMock(FileConverterInterface::class);
        $converter->expects(static::once())->method('isAvailable')->willReturn(false);
        $converter->expects(static::never())->method('canConvertMimetype');

        $sut = new ContentExtractor($converter, $this->createStub(LoggerInterface::class));

        $result = $sut->getExtracts(
            storageDiskFilePath: $this->makeStorageDiskFilePath(),
            file: FileReference::fromDisk($this->makeTempFile(self::PNG_CONTENT, '.png'), 'image.png'),
            filesystem: $this->stubFilesystem(),
        );

        static::assertNull($result);
    }

    // =========================================================================
    // getExtracts — unsupported MIME type must not vanish silently
    // =========================================================================

    public function testItLogsAWarningAndReturnsAnEmptyCollectionWhenTheConverterDoesNotSupportTheMimeType(): void
    {
        $converter = $this->createMock(FileConverterInterface::class);
        $converter->expects(static::once())->method('isAvailable')->willReturn(true);
        $converter->expects(static::once())->method('canConvertMimetype')->willReturn(false);

        $loggedMessage = null;
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(static::once())->method('warning')->willReturnCallback(
            static function (string|\Stringable $message) use (&$loggedMessage): void {
                $loggedMessage = (string)$message;
            }
        );

        $sut = new ContentExtractor($converter, $logger);

        $result = $sut->getExtracts(
            storageDiskFilePath: $this->makeStorageDiskFilePath(),
            file: FileReference::fromDisk($this->makeTempFile(self::PNG_CONTENT, '.png'), 'image.png'),
            filesystem: $this->stubFilesystem(),
        );

        static::assertInstanceOf(FileCollection::class, $result);
        static::assertCount(0, $result);

        static::assertNotNull($loggedMessage);
        static::assertStringContainsString('image.png', $loggedMessage);
        static::assertStringContainsString('image/png', $loggedMessage);
    }

    // =========================================================================
    // Helpers
    // =========================================================================

    /**
     * Builds the storage disk path a stored upload would be addressed by, derived from a real
     * {@see StoredFileIdentifier} instead of a hardcoded path. The path addresses the mocked
     * storage disk only (nothing is actually written there), which is why it deliberately does
     * not point into sys_get_temp_dir() — the file bytes live in real temp files instead.
     */
    private function makeStorageDiskFilePath(): string
    {
        $identifier = StoredFileIdentifier::fromCategoryAndFilename(StoredFileCategory::PRIVATE, 'file.txt');

        return Path::join($identifier->category->value, $identifier->uuid . '.blob');
    }
}
