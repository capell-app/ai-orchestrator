<?php

declare(strict_types=1);

use Capell\AIOrchestrator\Enums\AiGenerationRequestStatus;
use Capell\AIOrchestrator\Jobs\RunAiAssistantGenerationJob;
use Capell\AIOrchestrator\Models\AIGenerationHistory;
use Capell\AIOrchestrator\Models\AiGenerationRequest;
use Capell\AIOrchestrator\Support\Admin\AiAssistantPageResourceExtender;
use Capell\AIOrchestrator\Support\Ai\AIGenerationCache;
use Capell\AIOrchestrator\Support\Ai\AiResponse;
use Capell\AIOrchestrator\Support\Ai\PrismProvider;
use Capell\AIOrchestrator\Tests\Fixtures\AiAssistantFormHost;
use Capell\Core\Actions\Ai\HasUnreviewedAiContentAction;
use Capell\Core\Enums\AiDisclosure;
use Capell\Core\Models\AiProvenance;
use Capell\Core\Models\ContentLock;
use Capell\Core\Models\Page;
use Capell\Tests\Fixtures\Models\User;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Capell\Tests\Support\LaravelDefaultCache;
use Capell\Tests\Support\SchemaStateHarness;
use Filament\Actions\Action;
use Filament\Forms\Components\Placeholder;
use Filament\Forms\Components\Radio;
use Filament\Forms\Components\Textarea;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Actions;
use Filament\Schemas\Components\Wizard;
use Filament\Schemas\Components\Wizard\Step;
use Filament\Schemas\Schema;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Queue;
use Prism\Prism\Enums\FinishReason;
use Prism\Prism\Facades\Prism;
use Prism\Prism\Text\Response as PrismTextResponse;
use Prism\Prism\ValueObjects\Meta;
use Prism\Prism\ValueObjects\Usage;

uses(CreatesAdminUser::class);

beforeEach(function (): void {
    Queue::fake();
    test()->registerAndMigrateSettings(
        [
            '2026_05_10_190871_01_create_ai-orchestrator_settings',
            '2026_09_04_213000_01_encrypt_ai_orchestrator_api_key',
        ],
        dirname(__DIR__, 3) . '/database/settings',
    );

    // Fake the AI provider at the chat boundary so the real capability pipeline
    // (and its AIGenerationHistory write) runs deterministically.
    app()->instance(PrismProvider::class, new class([]) extends PrismProvider
    {
        public function chat(array $params): AiResponse
        {
            return new AiResponse(
                content: "- Alpha title\n- Beta title\n- Gamma title",
                tokensUsed: 12,
                model: 'fake-model',
                duration: 0.01,
            );
        }
    });
});

/** @param array<string, mixed> $data */
function stubApplyLivewire(array $data): SchemaStateHarness
{
    $livewire = new SchemaStateHarness;
    $livewire->data = $data;

    return $livewire;
}

/** @param array<string, mixed> $state */
function aiAssistantStep(SchemaStateHarness $livewire, array $state, int $index): Step
{
    $livewire->data = [...$livewire->data, ...$state];
    $action = resolve(AiAssistantPageResourceExtender::class)->actions()[0]->livewire($livewire);
    $schema = $action->getSchema(Schema::make($livewire)->statePath('data'));
    $wizard = $schema?->getComponents(withHidden: true)[0] ?? null;
    throw_unless($wizard instanceof Wizard, RuntimeException::class);
    $step = $wizard->getChildSchema()?->getComponents(withHidden: true)[$index] ?? null;
    throw_unless($step instanceof Step, RuntimeException::class);

    return $step;
}

/**
 * @param  array<string, mixed>  $inputs
 * @return array<array-key, mixed>
 */
function generateAiAssistantPayload(array $inputs, SchemaStateHarness $livewire): array
{
    aiAssistantStep($livewire, $inputs, 1)->callAfterValidation();
    $generated = $livewire->data['generated'] ?? null;
    throw_unless(is_array($generated), RuntimeException::class);

    return $generated;
}

/**
 * @param  array<string, mixed>  $generated
 * @return array<array-key, mixed>
 */
function aiAssistantReviewComponents(array $generated): array
{
    return aiAssistantStep(new SchemaStateHarness, ['generated' => $generated], 2)->getChildSchema()?->getComponents() ?? [];
}

/**
 * @param  array<string, mixed>  $data
 * @return array<string, mixed>
 */
function changedState(array $data, string $path, string $value): array
{
    Arr::set($data, $path, $value);

    return $data;
}

/** Presses the button under the suggestions. */
function aiAssistantSuggestAgain(SchemaStateHarness $livewire): void
{
    $components = aiAssistantStep($livewire, [], 2)->getChildSchema()?->getComponents() ?? [];
    $buttons = array_find($components, static fn (mixed $component): bool => $component instanceof Actions);
    throw_unless($buttons instanceof Actions, RuntimeException::class, 'The button is not shown.');
    $button = $buttons->getChildSchema()?->getComponents()[0] ?? null;
    throw_unless($button instanceof Action, RuntimeException::class);
    $button->call();
}

/** @param array<string, mixed> $data */
function applyAiAssistantSelections(SchemaStateHarness $livewire, array $data): void
{
    resolve(AiAssistantPageResourceExtender::class)->actions()[0]->livewire($livewire)->call(['data' => $data]);
}

/**
 * @return array<array-key, mixed>
 */
function asArray(mixed $value): array
{
    return is_array($value) ? $value : [];
}

/**
 * @return array<string, array<string, mixed>>
 */
function applyFormTranslations(): array
{
    return [
        'uuid-en' => ['language_id' => 1, 'title' => 'Old EN', 'content' => 'Old EN body', 'meta' => ['description' => 'Old EN meta']],
        'uuid-fr' => ['language_id' => 2, 'title' => 'Old FR', 'content' => 'Old FR body', 'meta' => ['description' => 'Old FR meta']],
    ];
}

it('queues the selected capability and returns the completed result on the next review attempt', function (): void {
    $this->actingAsAdmin();
    $livewire = stubApplyLivewire(['translations' => applyFormTranslations()]);

    $generated = generateAiAssistantPayload([
        'fields' => ['title'],
        'targetLanguageId' => 2,
        'keywords' => 'seo, marketing',
    ], $livewire);

    expect($generated)->toBe([]);
    Queue::assertPushed(RunAiAssistantGenerationJob::class, 1);
    expect(AIGenerationHistory::query()->count())->toBe(0);

    $request = AiGenerationRequest::query()->sole();
    $requestId = $request->getKey();
    throw_unless(is_int($requestId), RuntimeException::class, 'Expected an integer generation request key.');
    new RunAiAssistantGenerationJob($requestId)->handle();

    $completed = generateAiAssistantPayload([
        'fields' => ['title'],
        'targetLanguageId' => 2,
        'keywords' => 'seo, marketing',
    ], $livewire);

    expect($completed)->toMatchArray(['title' => ['Alpha title', 'Beta title', 'Gamma title']]);

    // The pipeline records exactly one history row for the single capability run.
    expect(AIGenerationHistory::query()->count())->toBe(1);
});

it('keeps the suggestions until somebody asks for others or the text of the page changes', function (): void {
    $this->actingAsAdmin();
    LaravelDefaultCache::use();
    app()->instance('prism', new \Prism\Prism\Prism);
    app()->instance(PrismProvider::class, new PrismProvider(['model' => 'gpt-4o-mini', 'max_retries' => 1], new AIGenerationCache('array', 120)));

    $answer = static fn (string $text): PrismTextResponse => new PrismTextResponse(steps: collect(), text: $text, finishReason: FinishReason::Stop, toolCalls: [], toolResults: [], usage: new Usage(3, 2), meta: new Meta('answer', 'gpt-4o-mini'), messages: collect());
    $fake = Prism::fake([$answer('- First title'), $answer('<p>First body</p>'), $answer('- First meta'), $answer('- Second title'), $answer('<p>Second body</p>'), $answer('- Second meta')]);
    $livewire = stubApplyLivewire(['translations' => applyFormTranslations()]);
    $ask = static fn (): array => generateAiAssistantPayload(['fields' => ['title', 'content', 'meta'], 'targetLanguageId' => 2, 'keywords' => 'seo, marketing'], $livewire);
    $work = static function (): void {
        $requestId = AiGenerationRequest::query()->sole()->getKey();
        throw_unless(is_int($requestId), RuntimeException::class, 'Expected an integer generation request key.');
        new RunAiAssistantGenerationJob($requestId)->handle();
    };

    expect($ask())->toBe([]);
    $work();
    expect($ask())->toMatchArray(['title' => ['First title'], 'content' => '<p>First body</p>', 'meta' => ['First meta']])
        // Back and Next, with words of the person's own in the box.
        ->and(data_get($livewire->data, 'apply.content'))->toBe('<p>First body</p>');
    $livewire->data = changedState($livewire->data, 'apply.content', '<p>First body, better</p>');
    expect($ask())->toMatchArray(['title' => ['First title']])
        ->and(data_get($livewire->data, 'apply.content'))->toBe('<p>First body, better</p>');
    // The panel closed and opened again.
    $livewire->data = Arr::except($livewire->data, ['generated', 'apply']);
    expect($ask())->toMatchArray(['title' => ['First title'], 'content' => '<p>First body</p>', 'meta' => ['First meta']]);
    $fake->assertCallCount(3);

    aiAssistantSuggestAgain($livewire);
    expect($livewire->data['generated'])->toBe([]);
    $work();
    expect($ask())->toMatchArray(['title' => ['Second title'], 'content' => '<p>Second body</p>', 'meta' => ['Second meta']]);
    $fake->assertCallCount(6);

    $livewire->data = changedState($livewire->data, 'translations.uuid-fr.content', 'Another FR body');
    expect($ask())->toBe([]);
});

it('asks again when the service gave nothing to keep', function (): void {
    $this->actingAsAdmin();
    $livewire = stubApplyLivewire(['translations' => applyFormTranslations()]);
    $ask = static fn (): array => generateAiAssistantPayload(['fields' => ['title'], 'targetLanguageId' => 2, 'keywords' => ''], $livewire);
    $ask();
    AiGenerationRequest::query()->sole()->update(['status' => AiGenerationRequestStatus::Completed, 'generated' => ['title' => []], 'failures' => ['title' => 'The service is busy.']]);

    $ask();
    $ask();
    Queue::assertPushed(RunAiAssistantGenerationJob::class, 2);
});

it('builds review components for title, content, and meta suggestions', function (): void {
    $components = aiAssistantReviewComponents([
        'title' => ['Title A', 'Title B'],
        'content' => '<p>Generated body</p>',
        'meta' => ['Meta A'],
    ]);

    expect($components)->toHaveCount(4)
        ->and($components[3] ?? null)->toBeInstanceOf(Actions::class);

    $title = $components[0] ?? null;
    $content = $components[1] ?? null;
    $meta = $components[2] ?? null;

    expect($title)->toBeInstanceOf(Radio::class)
        ->and($content)->toBeInstanceOf(Textarea::class)
        ->and($meta)->toBeInstanceOf(Radio::class);

    if ($title instanceof Radio && $content instanceof Textarea && $meta instanceof Radio) {
        expect($title->getName())->toBe('apply.title')
            ->and($content->getName())->toBe('apply.content')
            ->and($meta->getName())->toBe('apply.meta');
    }
});

it('shows an empty-state placeholder when nothing was generated', function (): void {
    $components = aiAssistantReviewComponents([]);

    expect($components)->toHaveCount(1);

    $placeholder = $components[0] ?? null;

    expect($placeholder)->toBeInstanceOf(Placeholder::class);

    if ($placeholder instanceof Placeholder) {
        expect($placeholder->getName())->toBe('review_empty');
    }
});

it('applies the reviewed selections to the translation matching the target language', function (): void {
    $livewire = stubApplyLivewire(['translations' => applyFormTranslations()]);

    applyAiAssistantSelections($livewire, [
        'targetLanguageId' => 2,
        'fields' => ['title', 'meta'],
        'apply' => ['title' => 'New FR Title', 'meta' => 'New FR Meta'],
    ]);

    $translations = asArray($livewire->data['translations'] ?? null);
    $french = asArray($translations['uuid-fr'] ?? null);
    $english = asArray($translations['uuid-en'] ?? null);

    expect($french['title'])->toBe('New FR Title')
        ->and(asArray($french['meta'])['description'])->toBe('New FR Meta')
        // content was not selected, so it is untouched...
        ->and($french['content'])->toBe('Old FR body')
        // ...and the EN sibling is never touched.
        ->and($english['title'])->toBe('Old EN')
        ->and(asArray($english['meta'])['description'])->toBe('Old EN meta');
});

it('applies nothing when no translation matches the target language', function (): void {
    $livewire = stubApplyLivewire(['translations' => applyFormTranslations()]);

    applyAiAssistantSelections($livewire, [
        'targetLanguageId' => 99,
        'fields' => ['title'],
        'apply' => ['title' => 'Should not land'],
    ]);

    $translations = asArray($livewire->data['translations'] ?? null);

    expect(asArray($translations['uuid-en'] ?? null)['title'])->toBe('Old EN')
        ->and(asArray($translations['uuid-fr'] ?? null)['title'])->toBe('Old FR');
});

/** @param array<string, mixed> $data */
function applyAiAssistantSelectionsToPage(Page $page, array $data): AiAssistantFormHost
{
    $host = new AiAssistantFormHost;
    $host->record = $page;
    $host->data = ['translations' => applyFormTranslations()];
    resolve(AiAssistantPageResourceExtender::class)->actions()[0]->livewire($host)->call(['data' => $data]);

    return $host;
}

it('records each applied field as unreviewed AI content, so the page cannot publish until a person reviews it', function (): void {
    config()->set('capell-ai-orchestrator.prism.provider', 'openai');
    config()->set('capell-ai-orchestrator.prism.model', 'gpt-4o-mini');

    app()->forgetScopedInstances();

    $editor = User::factory()->create();
    $page = Page::factory()->create();
    $this->actingAs($editor);

    expect(HasUnreviewedAiContentAction::run($page))->toBeFalse();

    $host = applyAiAssistantSelectionsToPage($page, [
        'targetLanguageId' => 2,
        'fields' => ['title', 'meta'],
        'apply' => ['title' => 'New FR Title', 'meta' => 'New FR Meta', 'content' => 'Not selected'],
    ]);

    $rows = AiProvenance::query()
        ->where('pageable_type', $page->getMorphClass())
        ->where('pageable_id', $page->getKey())
        ->orderBy('field')
        ->get();

    expect(asArray(asArray($host->data['translations'] ?? null)['uuid-fr'] ?? null)['title'])->toBe('New FR Title')
        ->and($rows->map(fn (AiProvenance $row): array => [$row->field, $row->language_id, $row->disclosure, $row->capability, $row->provider, $row->model, $row->actor_id])->all())
        ->toBe([
            ['meta.description', 2, AiDisclosure::Generated, 'ai-orchestrator.assistant.meta', 'openai', 'gpt-4o-mini', $editor->getKey()],
            ['title', 2, AiDisclosure::Generated, 'ai-orchestrator.assistant.title', 'openai', 'gpt-4o-mini', $editor->getKey()],
        ])
        ->and(HasUnreviewedAiContentAction::run($page))->toBeTrue();
});

it('records nothing when no assistant output reached the page', function (): void {
    $page = Page::factory()->create();

    applyAiAssistantSelectionsToPage($page, [
        'targetLanguageId' => 99,
        'fields' => ['title'],
        'apply' => ['title' => 'Should not land'],
    ]);

    expect(AiProvenance::query()->count())->toBe(0)
        ->and(HasUnreviewedAiContentAction::run($page))->toBeFalse();
});

// Catches: the assistant filling a page another editor has open and writing an unreviewed-AI record against it.
it('applies nothing and records no provenance when another editor holds the page lock', function (): void {
    $editor = User::factory()->create();
    $other = User::factory()->create();
    $page = Page::factory()->create();
    $this->actingAs($editor);
    ContentLock::query()->create([
        'user_id' => $other->getKey(),
        'model_type' => $page->getMorphClass(),
        'model_id' => $page->getKey(),
        'expires_at' => now()->addMinutes(10),
    ]);

    $host = applyAiAssistantSelectionsToPage($page, [
        'targetLanguageId' => 2,
        'fields' => ['title'],
        'apply' => ['title' => 'Should not land'],
    ]);

    expect(asArray(asArray($host->data['translations'] ?? null)['uuid-fr'] ?? null)['title'])->toBe('Old FR')
        ->and(AiProvenance::query()->count())->toBe(0)
        ->and(HasUnreviewedAiContentAction::run($page))->toBeFalse();
});

it('applies the output when the editor holds the lock themselves', function (): void {
    $editor = User::factory()->create();
    $page = Page::factory()->create();
    $this->actingAs($editor);
    ContentLock::query()->create([
        'user_id' => $editor->getKey(),
        'model_type' => $page->getMorphClass(),
        'model_id' => $page->getKey(),
        'expires_at' => now()->addMinutes(10),
    ]);

    $host = applyAiAssistantSelectionsToPage($page, [
        'targetLanguageId' => 2,
        'fields' => ['title'],
        'apply' => ['title' => 'New FR Title'],
    ]);

    expect(asArray(asArray($host->data['translations'] ?? null)['uuid-fr'] ?? null)['title'])->toBe('New FR Title');
});

it('says that nothing was asked on a site without background work', function (): void {
    $this->actingAsAdmin();
    app()->detectEnvironment(static fn (): string => 'production');
    config()->set(['queue.default' => 'of-the-site', 'queue.connections.of-the-site.driver' => 'sync', 'capell-ai-orchestrator.queue.connection' => null]);

    $generated = generateAiAssistantPayload([
        'fields' => ['title'],
        'targetLanguageId' => 2,
        'keywords' => 'seo, marketing',
    ], stubApplyLivewire(['translations' => applyFormTranslations()]));

    expect($generated)->toBe([]);
    Notification::assertNotified(__('capell-ai-orchestrator::package.ai_assistant_not_asked'));
});
