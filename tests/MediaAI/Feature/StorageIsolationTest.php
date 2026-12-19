<?php

declare(strict_types=1);

use Capell\Core\Models\Page;
use Capell\MediaAI\Actions\CaptureImageDoctorExecutionContextAction;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

it('preserves source media when another test application resets the same fake disk', function (): void {
    $diskName = 'media-ai-isolation-' . Str::uuid();
    $storagePath = storage_path();
    $neighbourStoragePath = storage_path('framework/testing/neighbour-' . Str::uuid());
    config()->set('filesystems.disks.' . $diskName, [
        'driver' => 'local',
        'root' => storage_path('app/' . $diskName),
    ]);
    $disk = Storage::fake($diskName);
    $neighbourDisk = null;

    try {
        $media = Page::factory()->create()
            ->addMedia(UploadedFile::fake()->image('source.jpg', 120, 80))
            ->toMediaCollection('default', $diskName);
        $capture = new CaptureImageDoctorExecutionContextAction;
        $digest = $capture->sourceDigest($media);

        // Model a neighbouring application with the same fake-disk name and worker token.
        app()->useStoragePath($neighbourStoragePath);
        $neighbourDisk = Storage::fake($diskName);
        app()->useStoragePath($storagePath);
        Storage::set($diskName, $disk);

        expect($capture->sourceDigest($media))->toBe($digest);
    } finally {
        app()->useStoragePath($storagePath);
        (new Filesystem)->deleteDirectory($disk->path(''));

        if ($neighbourDisk !== null) {
            (new Filesystem)->deleteDirectory($neighbourStoragePath);
        }
    }
});
