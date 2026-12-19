<?php

declare(strict_types=1);

namespace Capell\MediaAI\Actions;

use Capell\Admin\Support\MediaScope;
use Capell\Core\Models\Language;
use Capell\Core\Models\Media;
use Capell\Core\Models\Translation;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;
use RuntimeException;

/**
 * Puts back the alternative text and caption that an image doctor change replaced.
 * It refuses when the values were edited after the change, so a later edit is never lost.
 *
 * @method static list<string> run(Media $media, ?string $entryId, Authenticatable&Model $actor)
 */
final class RestoreImageDoctorMetadataAction
{
    use AsFake;
    use AsObject;

    /** @return list<string> */
    public function handle(Media $media, ?string $entryId, Authenticatable&Model $actor): array
    {
        if (! MediaScope::actorCanUseMedia($actor, $media) || ! Gate::forUser($actor)->allows('update', $media)) {
            throw new AuthorizationException((string) __('capell-ai-orchestrator::media-ai.restore_not_permitted'));
        }

        return DB::transaction(function () use ($media, $entryId, $actor): array {
            $media = Media::query()->whereKey($media->getKey())->lockForUpdate()->firstOrFail();
            $history = RecordImageDoctorMetadataChangeAction::history($media);
            $index = $this->entryIndex($history, $entryId);
            $entry = $history[$index];
            $previous = is_array($entry['previous'] ?? null) ? $entry['previous'] : [];
            $applied = is_array($entry['applied'] ?? null) ? $entry['applied'] : [];
            $language = Language::query()->where('code', $entry['language'] ?? null)->first();
            $translation = $language instanceof Language
                ? $media->translations()->where('language_id', $language->getKey())->first()
                : null;

            if (! $translation instanceof Translation) {
                throw new RuntimeException((string) __('capell-ai-orchestrator::media-ai.restore_conflict'));
            }

            $meta = is_array($translation->meta) ? $translation->meta : [];

            foreach ($applied as $field => $value) {
                if (($meta[$field] ?? null) !== $value) {
                    throw new RuntimeException((string) __('capell-ai-orchestrator::media-ai.restore_conflict'));
                }

                $restored = $previous[$field] ?? null;

                if (is_string($restored)) {
                    $meta[$field] = $restored;
                } else {
                    unset($meta[$field]);
                }
            }

            $translation->forceFill(['meta' => $meta])->save();

            $history[$index]['restored_at'] = now()->toISOString();
            $history[$index]['restored_by'] = $actor->getKey();
            $media->setCustomProperty(RecordImageDoctorMetadataChangeAction::HISTORY_PROPERTY, $history);
            $media->save();

            activity('media-ai')
                ->event('metadata_restored')
                ->causedBy($actor)
                ->performedOn($media)
                ->withProperties(['entry' => $entry['id'] ?? null, 'language' => $entry['language'] ?? null, 'restored' => $previous])
                ->log((string) __('capell-ai-orchestrator::media-ai.audit_metadata_restored'));

            return array_map(strval(...), array_keys($applied));
        });
    }

    /** @param list<array<string, mixed>> $history */
    private function entryIndex(array $history, ?string $entryId): int
    {
        for ($index = count($history) - 1; $index >= 0; $index--) {
            $entry = $history[$index];

            if (($entry['restored_at'] ?? null) === null && ($entryId === null || ($entry['id'] ?? null) === $entryId)) {
                return $index;
            }
        }

        throw new RuntimeException((string) __('capell-ai-orchestrator::media-ai.restore_entry_missing'));
    }
}
