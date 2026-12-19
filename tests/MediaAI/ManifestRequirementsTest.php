<?php

declare(strict_types=1);

use Capell\Admin\Contracts\Extenders\MediaEditActionExtender as AdminMediaEditActionExtender;
use Capell\Core\Contracts\Extensions\ChecksExtensionHealth;
use Capell\Core\Contracts\Extensions\ExtensionContribution;
use Capell\MediaAI\Console\Commands\QueueImageDoctorBatchCommand;
use Capell\MediaAI\Filament\MediaAIEditActionExtender;
use Capell\MediaAI\Health\MediaAIHealthCheck;
use Capell\MediaAI\Manifest\MediaAIBatchCommandContribution;
use Capell\MediaAI\Manifest\MediaAIEditActionContribution;
use Capell\MediaAI\Manifest\MediaAIHealthContribution;
use Illuminate\Support\Facades\File;

/**
 * @return array<string, mixed>
 */
function mediaAIManifest(): array
{
    return capell_json_file_array(dirname(__DIR__, 2) . '/capell.json');
}

/**
 * @return array<string, mixed>
 */
function mediaAIComposerManifest(): array
{
    return capell_json_file_array(dirname(__DIR__, 2) . '/composer.json');
}

/**
 * @param  array<string, mixed>  $manifest
 * @return array<string, mixed>
 */
function mediaAIManifestCommands(array $manifest): array
{
    $commands = $manifest['commands'] ?? [];

    return is_array($commands) ? $commands : [];
}

it('carries the Media AI image editing surface in the AI Orchestrator manifest and replaces the old package', function (): void {
    $manifest = mediaAIManifest();
    $composerManifest = mediaAIComposerManifest();

    expect($manifest['surfaces'] ?? null)->toBe(['admin', 'console'])
        ->and(data_get($manifest, 'product.tier'))->toBe('free')
        ->and(data_get($manifest, 'commercial.proposedLicense'))->toBe('free')
        ->and(mediaAIManifestCommands($manifest)['doctorBatch'] ?? null)->toBe('media-ai:doctor-batch')
        ->and(mediaAIManifestCommands($manifest)['restoreMetadata'] ?? null)->toBe('media-ai:restore-metadata')
        ->and($manifest['capabilities'] ?? [])->toContain('media-ai', 'media-ai-batch')
        ->and(data_get($manifest, 'dependencies.requires'))->not->toContain('capell-app/media-ai')
        ->and($composerManifest['replace'] ?? null)->toHaveKey('capell-app/media-ai', 'self.version')
        ->and(data_get($composerManifest, 'autoload.psr-4'))->toHaveKey('Capell\\MediaAI\\');
});

it('documents the frozen website generation media evidence boundary', function (): void {
    $contract = File::get(dirname(__DIR__, 2) . '/docs/website-generation-media-evidence-v1.md');

    expect($contract)->toContain('BuildWebsiteMediaResultAction')
        ->and($contract)->toContain('calls only its configured HTTPS acquisition provider')
        ->and($contract)->toMatch('/does not[^.]*mutate wallets/');
});

it('declares the media ai extension contributions in the package manifest', function (): void {
    $manifest = mediaAIManifest();

    expect($manifest['contributes'] ?? [])->toContain(
        [
            'type' => 'configurator',
            'class' => MediaAIEditActionContribution::class,
            'extenderClass' => MediaAIEditActionExtender::class,
            'tag' => AdminMediaEditActionExtender::TAG,
        ],
        [
            'type' => 'console-command',
            'class' => MediaAIBatchCommandContribution::class,
            'commands' => ['media-ai:doctor-batch'],
            'commandClasses' => [QueueImageDoctorBatchCommand::class],
        ],
        [
            'type' => 'health-check',
            'class' => MediaAIHealthContribution::class,
            'checkClass' => MediaAIHealthCheck::class,
        ],
    );
});

it('keeps media ai manifest contribution classes on core extension contracts', function (): void {
    expect(class_implements(MediaAIEditActionContribution::class))->toContain(ExtensionContribution::class)
        ->and(class_implements(MediaAIBatchCommandContribution::class))->toContain(ExtensionContribution::class)
        ->and(class_implements(MediaAIHealthContribution::class))->toContain(ChecksExtensionHealth::class)
        ->and(MediaAIHealthContribution::compatibleCapellApiVersion())->toBe('^1.0');
});
