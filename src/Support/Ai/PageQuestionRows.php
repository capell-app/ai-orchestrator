<?php

declare(strict_types=1);

namespace Capell\AIOrchestrator\Support\Ai;

use Capell\AIOrchestrator\Models\AiGenerationRequest;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Builder;

/**
 * The stored question of one person. The fingerprint names the person, and it is unique in the table: so there is
 * never a second open question of theirs, and nobody can read or stop somebody else's.
 */
final class PageQuestionRows
{
    /** After this long nobody is working on the question any more: no worker runs, or it was stopped. */
    public const int GIVE_UP_AFTER_SECONDS = 120;

    /** @return Builder<AiGenerationRequest> */
    public static function of(Authenticatable $person): Builder
    {
        return AiGenerationRequest::query()->where('fingerprint', self::fingerprint($person));
    }

    public static function fingerprint(Authenticatable $person): string
    {
        $id = $person->getAuthIdentifier();

        return hash('sha256', 'page-question|' . $person::class . '|' . (is_scalar($id) ? $id : ''));
    }
}
