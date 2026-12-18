<?php

declare(strict_types=1);

namespace Tests\Feature\OpenApi\Fixtures;

use App\Services\Storage\FileStorageService;

/**
 * Spec generation introspects the upload action's validation rules, which ask
 * the file storage for its MIME allow-list — a call that reaches the file
 * converter service over HTTP. Tests must not depend on that sidecar.
 */
trait StubsFileStorageMimeTypes
{
    private function stubFileStorageMimeTypes(): void
    {
        $this->mock(FileStorageService::class, static function ($mock): void {
            $mock->shouldReceive('getAllowedMimeTypes')->andReturn(['application/pdf']);
            $mock->shouldReceive('getMaxFileSize')->andReturn(10 * 1024 * 1024);
        });
    }
}
