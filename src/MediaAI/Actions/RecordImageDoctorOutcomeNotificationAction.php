<?php

declare(strict_types=1);

namespace Capell\MediaAI\Actions;

use Capell\MediaAI\Data\ImageDoctorExecutionContext;
use Capell\MediaAI\Data\ImageDoctorExecutionResultData;
use Capell\MediaAI\Enums\ImageDoctorExecutionOutcome;
use Filament\Notifications\DatabaseNotification as FilamentDatabaseNotification;
use Filament\Notifications\Notification;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Notifications\DatabaseNotification;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;
use Ramsey\Uuid\Uuid;

final class RecordImageDoctorOutcomeNotificationAction
{
    use AsFake;
    use AsObject;

    public function handle(
        ImageDoctorExecutionContext $context,
        ImageDoctorExecutionResultData $result,
        Notification $notification,
        ?string $notifiableClass,
        int|string|null $notifiableKey,
        ?string $executionId = null,
    ): void {
        if ($notifiableClass !== $context->actorClass
            || (string) $notifiableKey !== (string) $context->actorKey
            || ! is_subclass_of($context->actorClass, Model::class)) {
            return;
        }

        $actor = $context->actorClass::query()->find($context->actorKey);
        if (! $actor instanceof Model) {
            return;
        }

        // One identity survives queue:retry, including legacy digest-only payloads.
        $outcome = DatabaseNotification::query()->firstOrCreate([
            'id' => Uuid::uuid5(Uuid::NAMESPACE_URL, 'capell-media-ai:outcome:' . $context->actorClass . ':' . $context->actorKey . ':' . ($executionId ?? $result->applicationDigest))->toString(),
        ], [
            'type' => FilamentDatabaseNotification::class,
            'notifiable_type' => $actor->getMorphClass(),
            'notifiable_id' => $actor->getKey(),
            'data' => $notification->getDatabaseMessage(),
        ]);

        if (in_array($result->outcome, [ImageDoctorExecutionOutcome::Applied, ImageDoctorExecutionOutcome::Reviewable], true)) {
            // Atomically promote a previous failure. Failure callbacks only insert,
            // so they cannot downgrade committed success. Repeated success keeps
            // the editor's read state; a recovered outcome becomes unread again.
            DatabaseNotification::query()
                ->whereKey($outcome->getKey())
                ->where('data->status', '!=', 'success')
                ->update([
                    'data' => json_encode($notification->getDatabaseMessage(), JSON_THROW_ON_ERROR),
                    'read_at' => null,
                ]);
        }
    }
}
