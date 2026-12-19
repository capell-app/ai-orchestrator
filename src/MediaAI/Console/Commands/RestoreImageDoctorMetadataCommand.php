<?php

declare(strict_types=1);

namespace Capell\MediaAI\Console\Commands;

use Capell\Core\Models\Media;
use Capell\MediaAI\Actions\ResolveImageDoctorConsoleActorAction;
use Capell\MediaAI\Actions\RestoreImageDoctorMetadataAction;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Console\Command;
use RuntimeException;

final class RestoreImageDoctorMetadataCommand extends Command
{
    protected $signature = 'media-ai:restore-metadata
        {media : Media ID whose alternative text and caption should be restored}
        {entry? : History entry ID; defaults to the most recent change that has not been restored}
        {--actor= : User ID whose current media permission will be enforced}';

    protected $description = 'Restore the alternative text and caption that a Media AI image doctor change replaced.';

    public function handle(): int
    {
        $media = Media::query()->find($this->argument('media'));

        if (! $media instanceof Media) {
            $this->components->error((string) __('capell-ai-orchestrator::media-ai.source_unavailable'));

            return self::FAILURE;
        }

        $entry = $this->argument('entry');

        try {
            $fields = RestoreImageDoctorMetadataAction::run(
                $media,
                is_string($entry) && $entry !== '' ? $entry : null,
                ResolveImageDoctorConsoleActorAction::run(is_string($this->option('actor')) ? $this->option('actor') : null),
            );
        } catch (AuthorizationException|RuntimeException $exception) {
            $this->components->error($exception->getMessage());

            return self::FAILURE;
        }

        $this->components->info((string) __('capell-ai-orchestrator::media-ai.metadata_restored', ['fields' => implode(', ', $fields)]));

        return self::SUCCESS;
    }
}
