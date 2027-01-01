<?php

declare(strict_types=1);

namespace Capell\AIOrchestrator\Support\Assistant;

use Capell\Admin\Actions\Search\BuildScreenSearchEntriesAction;
use Capell\Admin\Data\Search\AdminSearchEntryData;
use Capell\Core\Actions\PublicRead\PageUrlsArePubliclyReadableAction;
use Capell\Core\Enums\PublishVisibilityStateEnum;
use Capell\Core\Enums\UrlTypeEnum;
use Capell\Core\Models\Blueprint;
use Capell\Core\Models\Page;
use Capell\Core\Models\PageUrl;
use Capell\Core\Support\Permissions\SiteAccess;
use Filament\Facades\Filament;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;

/**
 * What the AI service learns about the admin with a question: the names of the screens and of pages the person may open at
 * this moment, and what each screen is for. No words of a page, no address and no page of another site.
 *
 * A page that not everybody can read on the website is named only when the question names it. "Redundancies 2027" is
 * nobody's business until the person brings it up.
 */
final class AdminNames
{
    /** The public pages changed last. The search finds the others by the words of the question. */
    private const int MOST_PAGES = 100;

    private const int MOST_NAMED_PAGES = 20;

    private const int LONGEST_NAME = 120;

    public function text(string $question): string
    {
        return AdminAssistantAccess::onTheirSite(fn (): string => implode("\n", [
            '# Screens',
            ...array_map(fn (AdminSearchEntryData $screen): string => $this->line($screen->label, $screen->about), BuildScreenSearchEntriesAction::run()),
            '',
            '# Pages',
            ...$this->pages($question),
        ]), '');
    }

    /**
     * Which of these names of pages the AI service may learn from Capell: those that belong to public pages alone.
     *
     * @param  list<string>  $names
     * @return list<string>
     */
    public function publicAmong(array $names): array
    {
        if ($names === []) {
            return [];
        }

        $pages = $this->mayBeSeen($this->query()->whereIn('name', $names)->get());
        $public = $this->publicOf($pages);
        $nameOf = static fn (Page $page): string => $page->name;
        $private = $pages->whereNotIn('id', $public->pluck('id'))->map($nameOf)->all();

        return array_values(array_unique(array_diff($public->map($nameOf)->all(), $private)));
    }

    /** Whether everybody can read this page on the website, so that its name may go to the AI service unasked. */
    public function isPublic(Page $page): bool
    {
        return $this->publicOf($this->query()->whereKey($page->getKey())->get()->toBase())->isNotEmpty();
    }

    /** @return Collection<int, PageUrl> */
    private static function addressesOf(Page $page): Collection
    {
        return $page->pageUrls->toBase()
            ->filter(static fn (PageUrl $url): bool => $url->status && $url->type !== UrlTypeEnum::Redirect && $url->siteDomain?->status === true)
            ->values();
    }

    /** @return list<string> */
    private function pages(string $question): array
    {
        $public = $this->publicOf($this->mayBeSeen($this->query()->published()->latest('updated_at')->limit(self::MOST_PAGES)->get()));
        $pages = $public->merge($this->namedIn($question))->unique(static fn (Page $page): mixed => $page->getKey());
        $areOfSeveralSites = $pages->pluck('site_id')->unique()->count() > 1;
        $openSites = $public->pluck('site_id')->all();

        // A site in preparation is named as little as its pages: the question named one of those, not the site.
        return array_values($pages->map(fn (Page $page): string => $this->line(
            $page->name,
            $areOfSeveralSites && in_array($page->site_id, $openSites, true) ? $page->site?->name : null,
        ))->all());
    }

    /**
     * Compared here and not by the AI service, which is told nothing about the names that are not in the question.
     *
     * @return Collection<int, Page>
     */
    private function namedIn(string $question): Collection
    {
        $question = $this->comparable($question);
        $named = SiteAccess::current()->query(Page::class)
            ->pluck('name', 'id')
            ->filter(function (mixed $name) use ($question): bool {
                $name = is_string($name) ? $this->comparable($name) : '';

                return $name !== '' && preg_match('/(?<![\p{L}\p{N}])' . preg_quote($name, '/') . '(?![\p{L}\p{N}])/u', $question) === 1;
            })
            ->keys()
            ->take(self::MOST_NAMED_PAGES);

        return $named->isEmpty() ? collect() : $this->mayBeSeen($this->query()->whereKey($named)->get());
    }

    private function comparable(string $words): string
    {
        return Str::lower(Str::squish($words));
    }

    /** @return Builder<Page> */
    private function query(): Builder
    {
        return SiteAccess::current()->query(Page::class)->with(['blueprint', 'site', 'pageUrls.siteDomain']);
    }

    /**
     * @param  Collection<int, Page>  $pages
     * @return Collection<int, Page>
     */
    private function mayBeSeen(Collection $pages): Collection
    {
        $person = Filament::auth()->user();

        return $pages->filter(static fn (Page $page): bool => Gate::forUser($person)->allows('view', $page))->toBase();
    }

    /**
     * The pages everybody can read on the website and that stand in its lists, at each of their addresses. An address or
     * a page type that is switched off is served to nobody.
     *
     * @param  Collection<int, Page>  $pages
     * @return Collection<int, Page>
     */
    private function publicOf(Collection $pages): Collection
    {
        if ($pages->isEmpty()) {
            return $pages;
        }

        $served = Blueprint::query()->enabled()->accessible()->whereKey($pages->pluck('blueprint_id')->unique()->all())->pluck('id')->all();
        $live = $pages->filter(static fn (Page $page): bool => $page->publishVisibilityState() === PublishVisibilityStateEnum::published
            // A copy that somebody works on in Publishing Studio has the dates of the live page, and perhaps a new name.
            && in_array($page->getAttributes()['workspace_id'] ?? 0, [0, '0'], true)
            && $page->site?->status === true
            && in_array($page->blueprint_id, $served, false)
            && self::addressesOf($page)->isNotEmpty());
        $urls = $live->flatMap(static fn (Page $page): Collection => self::addressesOf($page))->values();
        $readable = PageUrlsArePubliclyReadableAction::run($urls);
        $closed = $urls->reject(static fn (PageUrl $url, int $index): bool => $readable[$index])->pluck('pageable_id')->all();

        return $live->reject(static fn (Page $page): bool => in_array($page->getKey(), $closed, false));
    }

    private function line(string $name, ?string $about): string
    {
        // A name on one line cannot pass for a heading or another entry of the list.
        $line = '- ' . Str::limit(Str::squish($name), self::LONGEST_NAME);

        return $about === null || $about === '' ? $line : $line . ' (' . Str::limit(Str::squish($about), self::LONGEST_NAME) . ')';
    }
}
