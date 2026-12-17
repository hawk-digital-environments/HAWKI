<?php

declare(strict_types=1);

namespace Tests\Concerns;

/**
 * Creates real temporary files and directories under {@see sys_get_temp_dir()} and removes
 * them again automatically in tearDown().
 *
 * Use this trait when a test needs actual bytes on a real disk (content sniffing via finfo,
 * stream reading, ...). For purely virtual paths on a mocked storage disk, use
 * {@see FilesystemMockingTrait} instead.
 *
 * The trait hooks into tearDown(); a test class that needs its own tearDown() must call
 * {@see removeTempFiles()} itself, because a class method silently overrides the trait's.
 */
trait TempFileTrait
{
    /**
     * Real files and directories created by this trait, removed by {@see removeTempFiles()}.
     *
     * @var string[]
     */
    private array $tempFiles = [];

    /**
     * Creates a real temporary file with the given content. The optional suffix is appended
     * to the generated name so that extension-aware code (and humans debugging a failed
     * test) see a meaningful file name.
     */
    private function makeTempFile(string $content = '', string $suffix = ''): string
    {
        $path = tempnam(sys_get_temp_dir(), 'hawki_test_');
        if ($suffix !== '') {
            // tempnam() already created the extensionless file, which would stay behind as
            // an empty orphan, so it is replaced by the suffixed name.
            unlink($path);
            $path .= $suffix;
        }
        file_put_contents($path, $content);

        return $this->tempFiles[] = $path;
    }

    /**
     * Creates a real temporary directory, including any missing parent directories.
     */
    private function makeTempDir(): string
    {
        $path = sys_get_temp_dir() . DIRECTORY_SEPARATOR . uniqid('hawki_test_dir_', true);
        mkdir($path, 0777, true);

        return $this->tempFiles[] = $path;
    }

    protected function tearDown(): void
    {
        $this->removeTempFiles();
        parent::tearDown();
    }

    /**
     * Removes all files and directories created by this trait. Runs automatically in
     * tearDown(); call it manually from a class-level tearDown() when one exists.
     */
    protected function removeTempFiles(): void
    {
        // Reverse order, so directories are emptied before they are removed themselves.
        foreach (array_reverse($this->tempFiles) as $path) {
            if (is_dir($path)) {
                $this->removeTempDir($path);
            } elseif (file_exists($path)) {
                unlink($path);
            }
        }
        $this->tempFiles = [];
    }

    private function removeTempDir(string $dir): void
    {
        foreach (scandir($dir) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $entryPath = $dir . DIRECTORY_SEPARATOR . $entry;
            if (is_dir($entryPath)) {
                $this->removeTempDir($entryPath);
            } else {
                unlink($entryPath);
            }
        }
        rmdir($dir);
    }
}
