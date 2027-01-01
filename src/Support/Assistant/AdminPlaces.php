<?php

declare(strict_types=1);

namespace Capell\AIOrchestrator\Support\Assistant;

use Capell\Admin\Filament\GlobalSearch\CapellGlobalSearchProvider;
use Capell\Admin\Filament\Resources\Pages\PageResource;
use Filament\GlobalSearch\GlobalSearchResult;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Support\Str;

/**
 * Looks up what an answer names, with the admin's own search and as the person who asked. It lists only what that person
 * may open at this moment, whatever the AI service wrote.
 *
 * `isNamed` marks a screen or a public page. Only those names may go to the service again with the next question: a draft
 * is named by the person alone, and anything else the search finds can be a customer or a member of staff.
 *
 * @phpstan-type Place array{title: string, about: string, url: string, isNamed: bool}
 */
final readonly class AdminPlaces
{
    private const int MOST_PLACES = 5;

    private const int LONGEST_ABOUT = 100;

    public function __construct(private CapellGlobalSearchProvider $search, private AdminNames $names) {}

    /**
     * The first match of each search comes before the second of any.
     *
     * @param  list<string>  $searches
     * @return list<Place>
     */
    public function of(array $searches): array
    {
        return AdminAssistantAccess::onTheirSite(function () use ($searches): array {
            $found = array_map($this->matches(...), $searches);
            $places = [];

            for ($rank = 0; $rank < self::MOST_PLACES; $rank++) {
                foreach ($found as $matches) {
                    if (isset($matches[$rank])) {
                        $places[$matches[$rank]['url']] ??= $matches[$rank];
                    }
                }
            }

            return array_slice(array_values($places), 0, self::MOST_PLACES);
        }, []);
    }

    /**
     * Screens and pages, those with exactly this name first. Anything else the search finds, such as a layout, only
     * when there is neither.
     *
     * @return list<Place>
     */
    private function matches(string $search): array
    {
        $screens = (string) __('capell-admin::palette.search_screens');
        $pages = PageResource::getPluralModelLabel();
        $exact = [];
        $close = [];
        $others = [];

        foreach ($this->search->getResults($search)->getCategories() as $kind => $results) {
            $results = array_filter([...is_iterable($results) ? $results : []], static fn (mixed $result): bool => $result instanceof GlobalSearchResult);
            $public = $kind === $pages ? $this->names->publicAmong(array_values(array_map(fn (GlobalSearchResult $result): string => $this->plain($result->title), $results))) : [];

            foreach ($results as $result) {
                $title = $this->plain($result->title);
                $place = $this->place((string) $kind, $result, $kind === $screens || in_array($title, $public, true));

                match (true) {
                    ! in_array($kind, [$screens, $pages], true) => $others[] = $place,
                    Str::lower($place['title']) === Str::lower($search) => $exact[] = $place,
                    default => $close[] = $place,
                };
            }
        }

        return $exact === [] && $close === [] ? $others : [...$exact, ...$close];
    }

    /** @return Place */
    private function place(string $kind, GlobalSearchResult $result, bool $isNamed): array
    {
        $details = array_filter(array_map($this->plain(...), array_values($result->details)), static fn (string $detail): bool => $detail !== '');

        return [
            'title' => $this->plain($result->title),
            'about' => Str::limit(implode(' · ', [Str::ucfirst($kind), ...$details]), self::LONGEST_ABOUT),
            'url' => $result->url,
            'isNamed' => $isNamed,
        ];
    }

    private function plain(string|Htmlable $text): string
    {
        return Str::squish($text instanceof Htmlable ? html_entity_decode(strip_tags($text->toHtml()), ENT_QUOTES | ENT_HTML5) : $text);
    }
}
