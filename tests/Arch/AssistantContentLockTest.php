<?php

declare(strict_types=1);

use Symfony\Component\Finder\Finder;

// Catches: a new assistant path that records AI provenance (a write against the page) without asking whether another
// editor holds the page lock first (CAP-4994).
it('requires every ai-orchestrator class that records AI provenance on a page to check the content lock', function (): void {
    $packagePath = dirname(__DIR__, 2);
    $violations = [];

    $files = (new Finder)
        ->files()
        ->in($packagePath . '/src')
        ->name('*.php')
        ->contains('RecordAiProvenanceAction');

    foreach ($files as $file) {
        if (! str_contains($file->getContents(), 'FindConflictingContentLockAction')) {
            $violations[] = str_replace($packagePath . '/', '', $file->getPathname());
        }
    }

    expect($violations)->toBe([]);
});
