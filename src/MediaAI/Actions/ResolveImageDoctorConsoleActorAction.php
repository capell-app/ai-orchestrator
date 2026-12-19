<?php

declare(strict_types=1);

namespace Capell\MediaAI\Actions;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use InvalidArgumentException;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;

/**
 * Resolves the user whose media permissions a Media AI console command enforces.
 *
 * @method static Authenticatable&Model run(?string $actorKey)
 */
final class ResolveImageDoctorConsoleActorAction
{
    use AsFake;
    use AsObject;

    public function handle(?string $actorKey): Authenticatable&Model
    {
        $actorClass = config('auth.providers.users.model');

        if ($actorKey === null || $actorKey === '' || ! is_string($actorClass) || ! is_subclass_of($actorClass, Model::class)) {
            throw new InvalidArgumentException((string) __('capell-ai-orchestrator::media-ai.console_actor_required'));
        }

        $actor = $actorClass::query()->find($actorKey);

        if (! $actor instanceof Model || ! $actor instanceof Authenticatable) {
            throw new InvalidArgumentException((string) __('capell-ai-orchestrator::media-ai.console_actor_missing', ['actor' => $actorKey]));
        }

        return $actor;
    }
}
