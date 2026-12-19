<?php

declare(strict_types=1);

namespace Capell\MediaAI\Tests;

use Capell\Admin\Providers\AdminServiceProvider;
use Capell\Admin\Providers\Filament\AdminPanelProvider;
use Capell\AIOrchestrator\Providers\AIOrchestratorServiceProvider;
use Capell\Core\Facades\CapellCore;
use Capell\Tests\AbstractTestCase;
use Illuminate\Filesystem\Filesystem;
use Livewire\LivewireServiceProvider;
use Override;

abstract class MediaAITestCase extends AbstractTestCase
{
    private ?string $isolatedStoragePath = null;

    #[Override]
    protected function tearDown(): void
    {
        try {
            parent::tearDown();
        } finally {
            if ($this->isolatedStoragePath !== null) {
                (new Filesystem)->deleteDirectory($this->isolatedStoragePath);
                $this->isolatedStoragePath = null;
            }
        }
    }

    #[Override]
    protected function getPackageServiceName(): string
    {
        return 'capell-media-ai';
    }

    /** @return class-string[] */
    #[Override]
    protected function getPackageProviders(mixed $app): array
    {
        return [
            ...parent::getPackageProviders($app),
            AdminServiceProvider::class,
            AdminPanelProvider::class,
            LivewireServiceProvider::class,
            AIOrchestratorServiceProvider::class,
        ];
    }

    #[Override]
    protected function getEnvironmentSetUp(mixed $app): void
    {
        // Concurrent Testbench runs reuse fake-disk names and parallel worker tokens.
        $this->isolatedStoragePath ??= sys_get_temp_dir() . '/capell-media-ai-storage-' . bin2hex(random_bytes(16));
        (new Filesystem)->ensureDirectoryExists($this->isolatedStoragePath);
        $app->useStoragePath($this->isolatedStoragePath);

        parent::getEnvironmentSetUp($app);

        CapellCore::forcePackageInstalled(AdminServiceProvider::$packageName);
        CapellCore::forcePackageInstalled(AIOrchestratorServiceProvider::$packageName);
    }
}
