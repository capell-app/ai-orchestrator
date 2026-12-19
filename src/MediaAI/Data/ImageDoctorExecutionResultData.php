<?php

declare(strict_types=1);

namespace Capell\MediaAI\Data;

use Capell\MediaAI\Enums\ImageDoctorExecutionOutcome;
use InvalidArgumentException;

final readonly class ImageDoctorExecutionResultData
{
    public function __construct(
        public ImageDoctorExecutionOutcome $outcome,
        public string $applicationDigest,
        public string $message,
        public ?ImageDoctorAppliedOutputData $output = null,
    ) {
        if (preg_match('/^[a-f0-9]{64}$/', $applicationDigest) !== 1) {
            throw new InvalidArgumentException('Image doctor execution requires a valid application digest.');
        }

        if (trim($message) === '') {
            throw new InvalidArgumentException('Image doctor execution requires a non-empty message.');
        }
    }

    public static function queued(string $applicationDigest, string $message): self
    {
        return new self(ImageDoctorExecutionOutcome::Queued, $applicationDigest, $message);
    }

    public static function reviewable(string $applicationDigest, string $message, ?ImageDoctorAppliedOutputData $output = null): self
    {
        return new self(ImageDoctorExecutionOutcome::Reviewable, $applicationDigest, $message, $output);
    }

    public static function applied(string $applicationDigest, string $message, ?ImageDoctorAppliedOutputData $output = null): self
    {
        return new self(ImageDoctorExecutionOutcome::Applied, $applicationDigest, $message, $output);
    }

    public static function refused(string $applicationDigest, string $message): self
    {
        return new self(ImageDoctorExecutionOutcome::Refused, $applicationDigest, $message);
    }

    public static function failed(string $applicationDigest, string $message): self
    {
        return new self(ImageDoctorExecutionOutcome::Failed, $applicationDigest, $message);
    }
}
