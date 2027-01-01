<?php

declare(strict_types=1);

use Capell\AiCreator\Actions\BuildManagedWebsiteGenerationRequestAction;
use Capell\AiCreator\Actions\GenerateManagedWebsiteDraftAction;
use Capell\AiCreator\Data\ManagedWebsiteGenerationRequestData;
use Capell\AiCreator\Data\ManagedWebsiteGenerationResultData;
use Capell\AIOrchestrator\Actions\RunAIOrchestratorCapabilityAction;
use Capell\AIOrchestrator\Data\Ai\ProviderCallAllowanceData;
use Capell\AIOrchestrator\Data\Ai\ProviderCallAuthorizationData;
use Capell\AIOrchestrator\Data\AIOrchestratorCapabilityData;
use Capell\AIOrchestrator\Data\AIOrchestratorRunData;
use Capell\AIOrchestrator\Enums\AIOrchestratorApprovalLevel;
use Capell\AIOrchestrator\Exceptions\AIOrchestratorPolicyGuardrailException;
use Capell\AIOrchestrator\Models\AIGenerationHistory;
use Capell\AIOrchestrator\Support\Ai\AIGenerationCache;
use Capell\AIOrchestrator\Support\Ai\AiResponse;
use Capell\AIOrchestrator\Support\Ai\PrismProvider;
use Capell\AIOrchestrator\Support\AIOrchestratorPolicyGuardrailRegistry;
use Capell\AiSpendCaps\Actions\BuildSpendReportAction;
use Capell\AiSpendCaps\Events\AiSpendWarningReached;
use Capell\AiSpendCaps\Filament\Pages\AiUsagePage;
use Capell\AiSpendCaps\Guardrails\SpendCapPolicyGuardrail;
use Capell\AiSpendCaps\Guardrails\SpendCapProviderCallGuard;
use Capell\AiSpendCaps\Notifications\AiSpendWarningNotification;
use Capell\AiSpendCaps\Settings\SpendCapSettings;
use Capell\AiSpendCaps\Support\ModelPrices;
use Capell\AiSpendCaps\Support\SpendCapChecker;
use Capell\Core\Models\Site;
use Capell\SeoSuite\Actions\GenerateAiImageAction;
use Capell\SeoSuite\DataObjects\AiImageData;
use Capell\Tests\Fixtures\Models\User;
use Capell\TranslationManager\Bridges\AIOrchestrator\PrismTranslationAITranslator;
use Capell\TranslationManager\Data\TranslationEntryData;
use Carbon\CarbonImmutable;
use Illuminate\Auth\GenericUser as ProviderUser;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Notification;
use Prism\Prism\Enums\FinishReason;
use Prism\Prism\Facades\Prism;
use Prism\Prism\Images\Response as ImageResponse;
use Prism\Prism\Testing\PrismFake;
use Prism\Prism\Text\Response;
use Prism\Prism\ValueObjects\GeneratedImage;
use Prism\Prism\ValueObjects\Meta;
use Prism\Prism\ValueObjects\Usage;

/** @param array<string, mixed> $overrides */
function spendCapSettings(array $overrides = []): SpendCapSettings
{
    $settings = Mockery::mock(SpendCapSettings::class)->makePartial();
    $values = ['monthly_budget' => 10.0, 'per_user_daily_limit' => 2.0, 'hard_stop' => true, 'warning_percent' => 80, 'warning_email' => 'owner@example.test', ...$overrides];

    foreach ($values as $property => $value) {
        $settings->{$property} = $value;
    }

    return $settings;
}

/** @param  array<string, mixed>  $overrides */
function spendCapGuardrail(array $overrides = []): SpendCapPolicyGuardrail
{
    app()->instance(SpendCapSettings::class, spendCapSettings($overrides));

    return new SpendCapPolicyGuardrail(new SpendCapChecker);
}

/** Records one run costing exactly $cost at the default 5/15 per million tokens: all prompt tokens. */
function recordSpend(float $cost, ?int $userId = 1, string $action = 'SuggestPageTitlesAction', ?int $siteId = null, ?CarbonImmutable $at = null): void
{
    $history = new AIGenerationHistory;
    $history->forceFill([
        'action' => $action,
        'model' => 'unpriced-model',
        'prompt_tokens' => (int) round($cost / 5 * 1_000_000),
        'completion_tokens' => 0,
        'total_tokens' => (int) round($cost / 5 * 1_000_000),
        'duration' => 0.1,
        'failed' => false,
        'created_by_user_id' => $userId,
        'site_id' => $siteId,
    ])->save();

    if ($at instanceof CarbonImmutable) {
        AIGenerationHistory::query()->whereKey($history->getKey())->toBase()->update(['created_at' => $at]);
    }
}

/** @return array{AIOrchestratorRunData, AIOrchestratorCapabilityData} */
function spendCapRun(?int $userId = 1): array
{
    return [
        new AIOrchestratorRunData('ai-authoring', 'suggest-title', '', [], $userId === null ? null : new ProviderUser(['id' => $userId])),
        new AIOrchestratorCapabilityData('suggest-title', 'Suggest title', 'x', stdClass::class, AIOrchestratorApprovalLevel::Draft),
    ];
}

/**
 * A prepared and authorised managed website draft against a faked provider.
 *
 * @return array{GenerateManagedWebsiteDraftAction, ManagedWebsiteGenerationRequestData, ProviderCallAuthorizationData, PrismFake}
 */
function managedWebsiteDraft(?int $userId, ?Usage $usage = null, ?string $responseText = null): array
{
    $designSpec = json_decode(
        file_get_contents(dirname(__DIR__, 4) . '/theme-foundation/tests/Fixtures/design-spec/v1-canonical.json') ?: throw new RuntimeException('Missing DesignSpec fixture.'),
        true,
        64,
        JSON_THROW_ON_ERROR,
    );

    $output = [
        'schemaVersion' => 1,
        'siteSpec' => [
            'site' => ['name' => 'Harbour Books'],
            'theme' => ['key' => 'default'],
            'pages' => [[
                'name' => 'Home',
                'slug' => 'home',
                'title' => 'Home',
                'pageType' => 'page',
                'sections' => [['type' => 'content', 'content' => '<p>Welcome.</p>']],
            ]],
            'initialVisibility' => 'private',
        ],
        'designSpec' => $designSpec,
        'mediaRequests' => [],
    ];

    app()->instance('prism', new \Prism\Prism\Prism);
    $fake = Prism::fake([
        new Response(collect(), $responseText ?? json_encode($output, JSON_THROW_ON_ERROR), FinishReason::Stop, [], [], $usage ?? new Usage(11, 7), new Meta('managed-run', 'managed-model'), collect()),
    ]);
    $provider = new PrismProvider(['max_retries' => 1]);
    $request = new BuildManagedWebsiteGenerationRequestAction($provider)->handle(
        'operation-1',
        'stage-1',
        4,
        ['business_name' => 'Harbour Books'],
        ['default'],
        ['page'],
        ['content'],
        'managed-model',
        500,
        userId: $userId,
    );
    $authorization = new ProviderCallAuthorizationData(
        'reservation-opaque',
        $request->operationIdentity,
        $request->stageIdentity,
        $request->fencingToken,
        'provider-call-1',
        $request->requestDigest,
        $request->validatedOutputIdentity,
        $request->validatorPolicyIdentity,
        $request->validatorPolicyDigest,
        new ProviderCallAllowanceData(1, 5000, 500),
        now()->addMinutes(5)->toDateTimeImmutable(),
    );

    return [new GenerateManagedWebsiteDraftAction($provider), $request, $authorization, $fake];
}

beforeEach(function (): void {
    Cache::flush();
    Notification::fake();
});

it('estimates spend from tokens with the longest matching model price', function (): void {
    $prices = new ModelPrices([
        'default' => ['input' => 5.0, 'output' => 15.0],
        'gpt-4o' => ['input' => 2.5, 'output' => 10.0],
        'gpt-4o-mini' => ['input' => 0.15, 'output' => 0.6],
    ]);

    expect($prices->estimate('gpt-4o-mini-2024', 1_000_000, 1_000_000))->toEqualWithDelta(0.75, 0.0001)
        ->and($prices->estimate('gpt-4o', 1_000_000, 0))->toEqualWithDelta(2.5, 0.0001)
        ->and($prices->estimate('something-else', 0, 1_000_000))->toEqualWithDelta(15.0, 0.0001);
});

it('denies a run past the monthly budget with a translated message', function (): void {
    recordSpend(10.5, userId: 7);
    [$run, $capability] = spendCapRun(userId: 1);
    $guardrail = spendCapGuardrail(['per_user_daily_limit' => 0.0]);

    expect($guardrail->allows($run, $capability))->toBeFalse()
        ->and($guardrail->denialMessage($run, $capability))->toBe(__('capell-ai-orchestrator::spend-caps.denied_monthly_budget'))
        ->and($guardrail->denialMessage($run, $capability))->not->toBe('capell-ai-orchestrator::spend-caps.denied_monthly_budget');
});

it('denies a person past their daily limit but not someone else', function (): void {
    recordSpend(2.5, userId: 1);
    $guardrail = spendCapGuardrail();

    [$first, $capability] = spendCapRun(userId: 1);
    [$second] = spendCapRun(userId: 2);

    expect($guardrail->allows($first, $capability))->toBeFalse()
        ->and($guardrail->denialMessage($first, $capability))->toBe(__('capell-ai-orchestrator::spend-caps.denied_daily_limit'))
        ->and($guardrail->allows($second, $capability))->toBeTrue();
});

it('does not count yesterday against the daily limit', function (): void {
    recordSpend(2.5, userId: 1, at: CarbonImmutable::now()->startOfDay()->subHour());
    [$run, $capability] = spendCapRun(userId: 1);

    expect((spendCapGuardrail(['monthly_budget' => 0.0]))->allows($run, $capability))->toBeTrue();
});

it('only warns when the hard stop is off', function (): void {
    recordSpend(50.0);
    [$run, $capability] = spendCapRun();

    expect((spendCapGuardrail(['hard_stop' => false]))->allows($run, $capability))->toBeTrue();
});

it('allows everything when no limits are set', function (): void {
    recordSpend(500.0);
    [$run, $capability] = spendCapRun();

    expect((spendCapGuardrail(['monthly_budget' => 0.0, 'per_user_daily_limit' => 0.0]))->allows($run, $capability))->toBeTrue();
});

it('sends the warning email once past the threshold and not again', function (): void {
    Event::fake([AiSpendWarningReached::class]);
    recordSpend(8.5, userId: 9);
    [$run, $capability] = spendCapRun(userId: 1);
    $guardrail = spendCapGuardrail(['per_user_daily_limit' => 0.0]);

    expect($guardrail->allows($run, $capability))->toBeTrue()
        ->and($guardrail->allows($run, $capability))->toBeTrue();

    Notification::assertSentOnDemandTimes(AiSpendWarningNotification::class, 1);
    Event::assertDispatchedTimes(AiSpendWarningReached::class, 1);
});

it('sends no warning below the threshold', function (): void {
    recordSpend(5.0, userId: 9);
    [$run, $capability] = spendCapRun(userId: 1);

    (spendCapGuardrail(['per_user_daily_limit' => 0.0]))->allows($run, $capability);

    Notification::assertNothingSent();
});

it('lists this month spend by capability, user and site', function (): void {
    recordSpend(3.0, userId: 1, action: 'SuggestPageTitlesAction', siteId: 5);
    recordSpend(1.0, userId: 2, action: 'GeneratorPageContentAction', siteId: 5);
    recordSpend(2.0, userId: null, action: 'GeneratorPageContentAction');
    recordSpend(99.0, userId: 1, at: CarbonImmutable::now()->startOfMonth()->subDay());

    $start = CarbonImmutable::now()->startOfMonth();
    $report = BuildSpendReportAction::run($start, $start->addMonth());

    expect($report->total)->toEqualWithDelta(6.0, 0.001)
        ->and($report->byCapability['SuggestPageTitlesAction'])->toEqualWithDelta(3.0, 0.001)
        ->and($report->byCapability['GeneratorPageContentAction'])->toEqualWithDelta(3.0, 0.001)
        ->and($report->byUser)->toHaveKeys(['1', '2', 'system'])
        ->and(collect($report->bySite)->get('5'))->toEqualWithDelta(4.0, 0.001)
        ->and(collect($report->bySite)->get('none'))->toEqualWithDelta(2.0, 0.001);
});

it('is registered with the orchestrator and stops a real capability run past the budget', function (): void {
    app()->instance(SpendCapSettings::class, spendCapSettings(['per_user_daily_limit' => 0.0]));
    recordSpend(12.0, userId: 9);

    expect(resolve(AIOrchestratorPolicyGuardrailRegistry::class)->guardrails())->toHaveKey('spend-caps');

    [$run] = spendCapRun(userId: null);
    $run->internal = true;

    expect(fn (): mixed => RunAIOrchestratorCapabilityAction::run($run))
        ->toThrow(AIOrchestratorPolicyGuardrailException::class, __('capell-ai-orchestrator::spend-caps.denied_monthly_budget'));
});

it('refuses a direct provider call past the budget and is registered with the orchestrator', function (): void {
    app()->instance(SpendCapSettings::class, spendCapSettings(['per_user_daily_limit' => 0.0]));
    recordSpend(11.0);

    $guards = resolve(AIOrchestratorPolicyGuardrailRegistry::class)->providerCallGuards();

    expect($guards)->toHaveKey('spend-caps')
        ->and(new SpendCapProviderCallGuard(new SpendCapChecker)->denialFor('gpt-4o', 1)?->message())
        ->toBe(__('capell-ai-orchestrator::spend-caps.denied_monthly_budget'));
});

it('prices rows that only record a total at the output rate', function (): void {
    $prices = new ModelPrices(['default' => ['input' => 5, 'output' => 15]]);

    expect($prices->estimate('x', 0, 0, 1_000_000))->toEqualWithDelta(15.0, 0.001)
        ->and($prices->estimate('x', 400_000, 100_000, 1_000_000))->toEqualWithDelta(2.0 + 1.5 + 7.5, 0.001);
});

it('never lets a failing warning email stop the run and tries again next time', function (): void {
    Notification::shouldReceive('route')->andThrow(new RuntimeException('smtp down'));
    recordSpend(9.0);
    [$run, $capability] = spendCapRun(null);

    expect(spendCapGuardrail(['per_user_daily_limit' => 0.0])->allows($run, $capability))->toBeTrue()
        ->and(Cache::has('capell-ai-spend-caps:warning:' . now()->format('Y-m')))->toBeFalse();
});

it('keeps the warning for later when no email address is set', function (): void {
    recordSpend(9.0);
    [$run, $capability] = spendCapRun(null);

    spendCapGuardrail(['per_user_daily_limit' => 0.0, 'warning_email' => ''])->allows($run, $capability);

    expect(Cache::has('capell-ai-spend-caps:warning:' . now()->format('Y-m')))->toBeFalse();
});

it('shows the usage page only to people allowed to view it', function (): void {
    $plain = new class(['id' => 9]) extends ProviderUser
    {
        public function can(string $ability): bool
        {
            return false;
        }
    };
    $allowed = new class(['id' => 10]) extends ProviderUser
    {
        public function can(string $ability): bool
        {
            return $ability === 'View:AiUsagePage';
        }
    };

    $this->actingAs($plain);
    expect(AiUsagePage::canAccess())->toBeFalse();

    $this->actingAs($allowed);
    expect(AiUsagePage::canAccess())->toBeTrue();
});

it('shows names, not raw ids, on the usage page tables', function (): void {
    $user = User::factory()->create(['name' => 'Alex Editor']);
    $site = Site::factory()->create(['name' => 'Harbour Café']);
    recordSpend(1.0, userId: (int) $user->getKey(), siteId: (int) $site->getKey());
    recordSpend(1.0, userId: null);
    recordSpend(1.0, userId: 99999);

    $tables = (new AiUsagePage)->tables();
    $users = array_column($tables['usage_by_user'], 'label');
    $sites = array_column($tables['usage_by_site'], 'label');

    expect($users)->toContain('Alex Editor', __('capell-ai-orchestrator::spend-caps.usage_label_system'), __('capell-ai-orchestrator::spend-caps.usage_label_deleted_user', ['id' => 99999]))
        ->and($sites)->toContain('Harbour Café', __('capell-ai-orchestrator::spend-caps.usage_label_no_site'))
        ->and($users)->not->toContain((string) $user->getKey())
        ->and($sites)->not->toContain((string) $site->getKey())->not->toContain('none');
});

it('names each AI action on the usage page in words', function (): void {
    recordSpend(1.0);
    recordSpend(1.0, action: 'page_question');
    recordSpend(1.0, action: 'ai_creator_site_spec');

    $actions = array_column((new AiUsagePage)->tables()['usage_by_capability'], 'label');

    expect($actions)->toHaveCount(3)->toContain('Page titles', 'Questions about a page', 'Ai Creator Site Spec');
});

it('enforces the hard stop before sending a managed website draft request', function (float $spent, ?int $userId, ?string $reason): void {
    $settings = spendCapSettings();
    app()->instance(SpendCapSettings::class, $settings);
    recordSpend($spent);
    $this->actingAs(new ProviderUser(['id' => 1]));

    [$action, $request, $authorization, $fake] = managedWebsiteDraft($userId);

    if ($reason !== null) {
        expect(fn (): ManagedWebsiteGenerationResultData => $action->handle($request, $authorization))
            ->toThrow(AIOrchestratorPolicyGuardrailException::class, __('capell-ai-orchestrator::spend-caps.' . $reason));
        $fake->assertCallCount(0);
        $settings->monthly_budget = 20.0;
        $settings->per_user_daily_limit = 20.0;
    }

    $draft = $action->handle($request, $authorization);

    expect($draft->appPayload->providerOutput)->toContain('Harbour Books');
    $fake->assertCallCount(1);

    $settings->monthly_budget = 1.0;
    $replayed = $action->handle($request, $authorization);

    expect($replayed->execution->replayed)->toBeTrue()
        ->and($replayed->appPayload->providerOutput)->toBe($draft->appPayload->providerOutput);
    $fake->assertCallCount(1);
})->with([
    'over monthly budget' => [11.0, null, 'denied_monthly_budget'],
    'under monthly budget without a user ID' => [3.0, null, null],
    'over daily limit with an explicit actor' => [3.0, 1, 'denied_daily_limit'],
]);

it('counts the tokens a managed website draft used towards the caps', function (?string $responseText): void {
    $settings = spendCapSettings(['monthly_budget' => 1.0, 'per_user_daily_limit' => 0.02, 'hard_stop' => true]);
    app()->instance(SpendCapSettings::class, $settings);
    // 4,000 input and 400 output tokens at the default 5/15 per million cost 0.026.
    [$action, $request, $authorization] = managedWebsiteDraft(1, new Usage(4000, 400), $responseText);
    $generate = function () use ($action, $request, $authorization): void {
        try {
            $action->handle($request, $authorization);
        } catch (InvalidArgumentException) {
            // Output the validator rejects has still been paid for.
        }
    };

    expect((new SpendCapChecker)->denial(1))->toBeNull();

    $generate();
    // A replayed call spends nothing, so it must not be counted again.
    $generate();

    $now = CarbonImmutable::now();
    $report = BuildSpendReportAction::run($now->startOfDay(), $now->endOfDay(), 1);

    expect($report->total)->toEqualWithDelta(0.026, 0.000001)
        ->and((new SpendCapChecker)->denial(1))->toBe(__('capell-ai-orchestrator::spend-caps.denied_daily_limit'))
        ->and(AIGenerationHistory::query()->sole()->input)->toBeNull()
        ->and(AIGenerationHistory::query()->sole()->output)->toBeNull();
})->with([
    'a validated draft' => [null],
    'output the validator rejects' => ['not json'],
]);

it('counts each AI translation somebody asks for towards the caps once', function (string $responseText): void {
    app()->instance(SpendCapSettings::class, spendCapSettings(['per_user_daily_limit' => 0.01]));
    $this->actingAs(new ProviderUser(['id' => 1]));
    app()->instance('prism', new \Prism\Prism\Prism);
    // 4,000 input and 400 output tokens at the listed gpt-4o price of 2.50/10 per million cost 0.014.
    $reply = new Response(collect(), $responseText, FinishReason::Stop, [], [], new Usage(4000, 400), new Meta('translation-run', 'translation-model'), collect());
    $fake = Prism::fake([$reply, $reply]);
    $translator = new PrismTranslationAITranslator(new PrismProvider(['model' => 'gpt-4o', 'max_retries' => 1], new AIGenerationCache('array', 120)));
    $translate = function () use ($translator): void {
        try {
            $translator->translateSelected('en', 'fr', [new TranslationEntryData('greeting', 'Hello', null, 'missing', true)]);
        } catch (UnexpectedValueException) {
            // A reply that cannot be read has still been paid for.
        }
    };

    $spentToday = static function (): float {
        $now = CarbonImmutable::now();

        return BuildSpendReportAction::run($now->startOfDay(), $now->endOfDay(), 1)->total;
    };

    $translate();

    expect($spentToday())->toEqualWithDelta(0.014, 0.000001)
        ->and((new SpendCapChecker)->denial(1))->toBe(__('capell-ai-orchestrator::spend-caps.denied_daily_limit'));

    // Asking again is a new paid request, so the limit stops it before it is sent.
    expect($translate(...))->toThrow(AIOrchestratorPolicyGuardrailException::class);
    $fake->assertCallCount(1);

    // Without the hard stop it is sent, once, and counted like the first.
    app()->instance(SpendCapSettings::class, spendCapSettings(['hard_stop' => false]));
    $translate();

    $fake->assertCallCount(2);
    expect(AIGenerationHistory::query()->count())->toBe(2)
        ->and($spentToday())->toEqualWithDelta(0.028, 0.000001);
})->with([
    'a usable reply' => ['{"translations":{"greeting":"Bonjour"}}'],
    'an unreadable reply' => ['not json'],
]);

it('refuses ordinary chat before sending when a spend cap is reached', function (float $spend, bool $signedIn, bool $circuitOpen, string $reason): void {
    app()->instance(SpendCapSettings::class, spendCapSettings());
    recordSpend($spend);
    if ($signedIn) {
        $this->actingAs(new ProviderUser(['id' => 1]));
    }

    app()->instance('prism', new \Prism\Prism\Prism);
    $fake = Prism::fake();
    $provider = new PrismProvider(['max_retries' => 1]);
    if ($circuitOpen) {
        Cache::put($provider->circuitBreakerKey(), ['failures' => 5]);
    }

    try {
        expect(fn (): AiResponse => $provider->chat(['messages' => [['role' => 'user', 'content' => 'Suggest a title']]]))
            ->toThrow(AIOrchestratorPolicyGuardrailException::class, __('capell-ai-orchestrator::spend-caps.' . $reason));
    } finally {
        $fake->assertCallCount(0);
    }
})->with([
    'signed-in editor over daily limit' => [3.0, true, false, 'denied_daily_limit'],
    'monthly budget reached' => [11.0, false, false, 'denied_monthly_budget'],
    'monthly budget reached with the circuit open' => [11.0, false, true, 'denied_monthly_budget'],
]);

it('returns cached chat output after the budget is reached', function (): void {
    app()->instance(SpendCapSettings::class, spendCapSettings());
    app()->instance('prism', new \Prism\Prism\Prism);

    $fake = Prism::fake([
        new Response(collect(), 'Harbour Books', FinishReason::Stop, [], [], new Usage(11, 7), new Meta('chat-run', 'gpt-4o'), collect()),
    ]);
    $provider = new PrismProvider(['max_retries' => 1], new AIGenerationCache('array', 120));
    $params = ['messages' => [['role' => 'user', 'content' => 'Suggest a title']]];
    $provider->chat($params);

    recordSpend(11.0);
    $cached = $provider->chat($params);

    expect($cached->content)->toBe('Harbour Books')
        ->and($cached->metadata['cache_hit'])->toBeTrue();
    $fake->assertCallCount(1);
});

it('refuses SEO image generation before sending when the monthly budget is reached', function (): void {
    app()->instance(SpendCapSettings::class, spendCapSettings());
    recordSpend(11.0);

    app()->instance('prism', new \Prism\Prism\Prism);
    $fake = Prism::fake([
        new ImageResponse([new GeneratedImage(url: 'https://example.test/cover.png')], new Usage(0, 0), new Meta('image-run', 'dall-e-3')),
    ]);

    try {
        expect(fn (): string => GenerateAiImageAction::run(new AiImageData('A book cover')))
            ->toThrow(AIOrchestratorPolicyGuardrailException::class, __('capell-ai-orchestrator::spend-caps.denied_monthly_budget'));
    } finally {
        $fake->assertCallCount(0);
    }
});
