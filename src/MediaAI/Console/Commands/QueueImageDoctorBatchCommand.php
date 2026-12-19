<?php

declare(strict_types=1);

namespace Capell\MediaAI\Console\Commands;

use Capell\MediaAI\Actions\QueueBatchImageDoctorRequestsAction;
use Capell\MediaAI\Actions\ResolveImageDoctorConsoleActorAction;
use Capell\MediaAI\Data\ImageDoctorRequest;
use Illuminate\Console\Command;
use InvalidArgumentException;
use RuntimeException;

final class QueueImageDoctorBatchCommand extends Command
{
    protected $signature = 'media-ai:doctor-batch
        {--operation=improve : Image doctor operation}
        {--instructions=Generate accessible alt text and a concise caption. : Provider instructions}
        {--locale= : Locale/language code for generated metadata}
        {--limit= : Maximum media rows to queue}
        {--all-images : Include images that already have localized alt text}
        {--overwrite-metadata : Replace existing alternative text and captions; each replacement is recorded and can be restored with media-ai:restore-metadata}
        {--model= : Optional provider model hint}
        {--actor= : User ID whose current media permission will be enforced}';

    protected $description = 'Queue Media AI image doctor jobs for a batch of image media records.';

    public function handle(): int
    {
        $operation = $this->stringOption('operation') ?? 'improve';

        if (! in_array($operation, ImageDoctorRequest::OPERATIONS, true)) {
            throw new InvalidArgumentException(sprintf('Unsupported Media AI operation [%s].', $operation));
        }

        try {
            $queued = QueueBatchImageDoctorRequestsAction::run(
                operation: $operation,
                instructions: $this->stringOption('instructions') ?? '',
                locale: $this->stringOption('locale'),
                limit: $this->integerOption('limit'),
                missingAltOnly: $this->option('all-images') !== true,
                model: $this->stringOption('model'),
                actor: ResolveImageDoctorConsoleActorAction::run($this->stringOption('actor')),
                overwriteMetadata: $this->option('overwrite-metadata') === true,
            );
        } catch (RuntimeException $runtimeException) {
            $this->components->error($runtimeException->getMessage());

            return self::FAILURE;
        }

        $this->components->info((string) __('capell-ai-orchestrator::media-ai.batch_queued', ['count' => $queued]));

        return self::SUCCESS;
    }

    private function stringOption(string $name): ?string
    {
        $value = $this->option($name);

        return is_string($value) && $value !== '' ? $value : null;
    }

    private function integerOption(string $name): ?int
    {
        $value = $this->option($name);

        return is_numeric($value) ? max(0, (int) $value) : null;
    }
}
