<?php

declare(strict_types=1);

namespace Capell\MediaAI\Actions;

use Capell\Core\Models\Media;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;

/**
 * Keeps the previous alternative text and caption on the source media, so an applied
 * change can be restored, and writes an audit entry naming the actor.
 *
 * @method static string run(Media $media, Model $actor, string $languageCode, array<string, array{previous: ?string, applied: string}> $changes, string $operation)
 */
final class RecordImageDoctorMetadataChangeAction
{
    use AsFake;
    use AsObject;

    public const string HISTORY_PROPERTY = 'capell_media_ai.metadata_history';

    /** @return list<array<string, mixed>> */
    public static function history(Media $media): array
    {
        $history = $media->getCustomProperty(self::HISTORY_PROPERTY, []);

        if (! is_array($history)) {
            return [];
        }

        $entries = [];

        foreach ($history as $entry) {
            if (is_array($entry)) {
                /** @var array<string, mixed> $entry */
                $entries[] = $entry;
            }
        }

        return $entries;
    }

    /**
     * @param  array<string, array{previous: ?string, applied: string}>  $changes
     */
    public function handle(Media $media, Model $actor, string $languageCode, array $changes, string $operation): string
    {
        $entryId = (string) Str::uuid();
        $overwrote = array_any($changes, static fn (array $change): bool => $change['previous'] !== null);

        $history = self::history($media);
        $history[] = [
            'id' => $entryId,
            'language' => $languageCode,
            'operation' => $operation,
            'previous' => array_map(static fn (array $change): ?string => $change['previous'], $changes),
            'applied' => array_map(static fn (array $change): string => $change['applied'], $changes),
            'actor_type' => $actor->getMorphClass(),
            'actor_key' => $actor->getKey(),
            'applied_at' => now()->toISOString(),
            'restored_at' => null,
        ];

        $limit = config('capell-media-ai.image_doctor.metadata_history_limit', 20);
        $limit = is_int($limit) ? max(1, $limit) : 20;

        $media->setCustomProperty(self::HISTORY_PROPERTY, array_slice($history, -$limit));
        $media->save();

        activity('media-ai')
            ->event($overwrote ? 'metadata_overwritten' : 'metadata_filled')
            ->causedBy($actor)
            ->performedOn($media)
            ->withProperties([
                'entry' => $entryId,
                'language' => $languageCode,
                'operation' => $operation,
                'changes' => $changes,
            ])
            ->log((string) ($overwrote ? __('capell-ai-orchestrator::media-ai.audit_metadata_overwritten') : __('capell-ai-orchestrator::media-ai.audit_metadata_filled')));

        return $entryId;
    }
}
