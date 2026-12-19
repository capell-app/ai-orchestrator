<?php

declare(strict_types=1);

namespace Capell\MediaAI\Jobs;

use Capell\MediaAI\Actions\ExecuteImageDoctorRequestAction;
use Capell\MediaAI\Actions\NotifyImageDoctorFinalFailureAction;
use Capell\MediaAI\Data\ImageDoctorExecutionContext;
use Capell\MediaAI\Data\ImageDoctorRequest;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

final class RunImageDoctorJob implements ShouldBeEncrypted, ShouldBeUnique, ShouldQueue
{
    use Queueable {
        __unserialize as private unserializeQueueable;
    }

    /**
     * Only transient provider failures are retried (refused and deterministic outcomes
     * return without throwing), once, after a pause, with the same execution id.
     */
    public int $tries = 2;

    public int $timeout = 120;

    public int $uniqueFor = 3600;

    public readonly string $applicationDigest;

    // Older queued payloads omit this property; reads below retain that compatibility.
    public string $executionId;

    public function __construct(
        public readonly ImageDoctorExecutionContext $context,
        public readonly string $operation,
        public readonly string $instructions,
        public readonly ?string $locale,
        public readonly ?string $model,
        public readonly ?string $notifiableClass,
        public readonly int|string|null $notifiableKey,
        public readonly bool $overwriteMetadata = false,
    ) {
        $this->executionId = (string) Str::uuid();
        $this->applicationDigest = $this->request()->applicationDigest($context);
    }

    /** @param array<string, mixed> $values */
    public function __unserialize(array $values): void
    {
        $values['overwriteMetadata'] ??= false;
        $this->unserializeQueueable($values);
    }

    /** @return list<int> */
    public function backoff(): array
    {
        return [30];
    }

    public function uniqueId(): string
    {
        return $this->applicationDigest;
    }

    public function handle(): void
    {
        $result = ExecuteImageDoctorRequestAction::run(
            $this->context,
            $this->request(),
            $this->notifiableClass,
            $this->notifiableKey,
            $this->executionId ?? null,
        );

        if ($result->outcome->shouldRetry()) {
            throw new RuntimeException($result->message);
        }
    }

    public function failed(?Throwable $exception): void
    {
        NotifyImageDoctorFinalFailureAction::run(
            $this->context,
            $this->request(),
            $this->notifiableClass,
            $this->notifiableKey,
            $this->executionId ?? null,
        );
    }

    private function request(): ImageDoctorRequest
    {
        return new ImageDoctorRequest(
            operation: $this->operation,
            instructions: $this->instructions,
            locale: $this->locale,
            model: $this->model,
            overwriteMetadata: $this->overwriteMetadata,
        );
    }
}
