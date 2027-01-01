<?php

declare(strict_types=1);

namespace Capell\MediaAI\Actions;

use Capell\Core\Models\Language;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;

/**
 * The language an image's alternative text and caption are saved in. Somebody can use the admin in a language the
 * website does not have; the default language takes its place, and the image service has to be asked in that one.
 *
 * @method static ?Language run(?string $locale)
 */
final class ResolveImageDoctorLanguageAction
{
    use AsFake;
    use AsObject;

    public function handle(?string $locale): ?Language
    {
        $code = $locale !== null && $locale !== '' ? $locale : app()->getLocale();

        return Language::query()
            ->where('code', $code)
            ->first()
            ?? Language::query()->default()->ordered()->first()
            ?? Language::query()->ordered()->first();
    }
}
