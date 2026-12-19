<?php

declare(strict_types=1);

namespace Capell\MediaAI\Filament;

use Capell\Admin\Contracts\Extenders\MediaEditActionExtender;
use Capell\Admin\Filament\Resources\Media\Pages\EditMedia;
use Capell\Core\Models\Media;
use Capell\MediaAI\Actions\CaptureImageDoctorExecutionContextAction;
use Capell\MediaAI\Actions\QueueImageDoctorRequestAction;
use Capell\MediaAI\Actions\ResolveMediaAIEnabledAction;
use Capell\MediaAI\Contracts\ImageDoctor;
use Capell\MediaAI\Data\ImageDoctorRequest;
use Capell\MediaAI\Support\NullImageDoctor;
use Closure;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Notifications\Notification;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;
use Override;

final class MediaAIEditActionExtender implements MediaEditActionExtender
{
    #[Override]
    public function getHeaderActions(EditMedia $page): array
    {
        return [
            Action::make('doctor-image')
                ->label(__('capell-ai-orchestrator::media-ai.doctor_image'))
                ->icon('heroicon-o-sparkles')
                ->color('gray')
                ->modalDescription(__('capell-ai-orchestrator::media-ai.doctor_image_description'))
                ->schema([
                    Select::make('operation')
                        ->label(__('capell-ai-orchestrator::media-ai.operation'))
                        ->options(__('capell-ai-orchestrator::media-ai.operations'))
                        ->default('improve')
                        ->required()
                        ->in(ImageDoctorRequest::OPERATIONS),
                    Select::make('metadata_policy')
                        ->label(__('capell-ai-orchestrator::media-ai.metadata_policy'))
                        ->options([
                            'preserve' => __('capell-ai-orchestrator::media-ai.metadata_preserve'),
                            'overwrite' => __('capell-ai-orchestrator::media-ai.metadata_overwrite'),
                        ])
                        ->default('preserve')
                        ->required()
                        ->in(['preserve', 'overwrite']),
                    Textarea::make('instructions')
                        ->label(__('capell-ai-orchestrator::media-ai.instructions'))
                        ->placeholder(__('capell-ai-orchestrator::media-ai.instructions_placeholder'))
                        ->rows(4)
                        ->maxLength(ImageDoctorRequest::MAX_INSTRUCTION_CHARACTERS)
                        ->rules([
                            static fn (): Closure => static function (string $attribute, mixed $value, Closure $fail): void {
                                if (is_string($value) && strlen($value) > ImageDoctorRequest::MAX_INSTRUCTION_BYTES) {
                                    $message = __('capell-ai-orchestrator::media-ai.instructions_too_large');
                                    $fail(is_string($message) ? $message : 'The instructions are too large.');
                                }
                            },
                        ])
                        ->required(),
                ])
                ->authorize(fn (Media $record): bool => Gate::allows('update', $record))
                ->visible(fn (Media $record): bool => $record->isImage() && ResolveMediaAIEnabledAction::run())
                // Shown but unavailable until an image service is connected, so an editor
                // who expected it learns why instead of finding nothing.
                ->disabled(fn (): bool => $this->unavailableReason() !== null)
                ->tooltip(fn (): ?string => $this->unavailableReason())
                ->action(function (Media $record, array $data): void {
                    Gate::authorize('update', $record);

                    $user = auth()->user();

                    if (! $user instanceof Model || ! $user instanceof Authenticatable) {
                        return;
                    }

                    $rateLimitKey = $this->rateLimitKey($user, $record);
                    $maxAttempts = $this->maxAttempts();

                    if ($maxAttempts > 0 && RateLimiter::hit($rateLimitKey, $this->decaySeconds()) > $maxAttempts) {
                        Notification::make('capell_media_ai_image_doctor_rate_limited')
                            ->title(__('capell-ai-orchestrator::media-ai.rate_limited', [
                                'seconds' => RateLimiter::availableIn($rateLimitKey),
                            ]))
                            ->warning()
                            ->send();

                        return;
                    }

                    $context = CaptureImageDoctorExecutionContextAction::run($record, $user);
                    $request = new ImageDoctorRequest(
                        operation: $this->dataString($data, 'operation', 'improve'),
                        instructions: $this->dataString($data, 'instructions'),
                        locale: app()->getLocale(),
                        model: $this->model(),
                        overwriteMetadata: ($data['metadata_policy'] ?? 'preserve') === 'overwrite',
                    );

                    QueueImageDoctorRequestAction::run(
                        context: $context,
                        request: $request,
                        notifiableClass: $user::class,
                        notifiableKey: $this->modelKey($user),
                    );

                    Notification::make('capell_media_ai_image_doctor_queued')
                        ->title(__('capell-ai-orchestrator::media-ai.queued'))
                        ->success()
                        ->send();
                }),
        ];
    }

    private function rateLimitKey(?Model $user, Media $media): string
    {
        return sprintf(
            'capell-media-ai:image-doctor:%s:%s',
            $user instanceof Model ? $user::class . ':' . $this->stringValue($this->modelKey($user)) : 'guest',
            $this->stringValue($this->modelKey($media)),
        );
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function dataString(array $data, string $key, string $fallback = ''): string
    {
        $value = $data[$key] ?? null;

        return is_string($value) && $value !== '' ? $value : $fallback;
    }

    private function modelKey(?Model $model): int|string|null
    {
        if (! $model instanceof Model) {
            return null;
        }

        $key = $model->getKey();

        return is_int($key) || is_string($key) ? $key : null;
    }

    private function stringValue(int|string|null $value): string
    {
        return $value === null ? '' : (string) $value;
    }

    private function maxAttempts(): int
    {
        $maxAttempts = config('capell-media-ai.image_doctor.rate_limit.max_attempts', 10);

        return is_numeric($maxAttempts) ? max(0, (int) $maxAttempts) : 10;
    }

    private function decaySeconds(): int
    {
        $decaySeconds = config('capell-media-ai.image_doctor.rate_limit.decay_seconds', 3600);

        return is_numeric($decaySeconds) ? max(1, (int) $decaySeconds) : 3600;
    }

    private function model(): ?string
    {
        $model = config('capell-media-ai.image_doctor.model');

        return is_string($model) && $model !== '' ? $model : null;
    }

    private function unavailableReason(): ?string
    {
        $doctor = resolve(ImageDoctor::class);

        if (! $doctor instanceof NullImageDoctor) {
            return null;
        }

        return (string) __('capell-ai-orchestrator::media-ai.doctor_image_unavailable');
    }
}
