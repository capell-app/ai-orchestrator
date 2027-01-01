<?php

declare(strict_types=1);

namespace Capell\AIOrchestrator\Support\Assistant;

use Capell\Admin\Filament\Plugin\CapellAdminPlugin;
use Capell\Admin\Support\PaletteAccess;
use Capell\Admin\Support\Permissions\CapellAbility;
use Capell\AIOrchestrator\Support\Ai\AiConnection;
use Capell\Core\Contracts\Permissions\UserAccess;
use Closure;
use Filament\Facades\Filament;
use Illuminate\Contracts\Auth\Authenticatable;

/** The assistant is for people who add or change pages. Asked again at every question, in the site they are working on. */
final class AdminAssistantAccess
{
    private const array PAGE_RIGHTS = ['Create:Page', 'Update:Page'];

    /** Without a key, or while a paid service has no monthly limit, the admin shows no sign of an assistant. */
    public static function shown(): bool
    {
        return self::isCapellPanel() && AiConnection::answersPageQuestions() && self::mayAsk();
    }

    public static function mayAsk(): bool
    {
        return self::onTheirSite(static function (): bool {
            $person = Filament::auth()->user();

            return $person instanceof Authenticatable && (
                resolve(UserAccess::class)->isGlobalAdministrator($person)
                || array_any(self::PAGE_RIGHTS, static fn (string $right): bool => CapellAbility::allowsFor($person, $right))
            );
        }, false);
    }

    /** An application can have panels of its own beside Capell's. */
    public static function isCapellPanel(): bool
    {
        return Filament::getCurrentPanel()?->hasPlugin(CapellAdminPlugin::ID) === true;
    }

    /**
     * Runs something with the rights the person has at this moment on the site they are working on.
     *
     * @template TResult
     *
     * @param  Closure(): TResult  $run
     * @param  TResult  $otherwise  for somebody who is not signed in
     * @return TResult
     */
    public static function onTheirSite(Closure $run, mixed $otherwise): mixed
    {
        return resolve(PaletteAccess::class)->inSiteScope($run, $otherwise);
    }
}
