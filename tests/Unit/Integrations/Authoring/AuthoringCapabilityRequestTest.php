<?php

declare(strict_types=1);

use Capell\AIOrchestrator\Actions\Ai\RecordAiGenerationAction;
use Capell\AIOrchestrator\Data\AIOrchestratorCapabilityData;
use Capell\AIOrchestrator\Data\AIOrchestratorRunData;
use Capell\AIOrchestrator\Integrations\Authoring\AIAuthoringModule;
use Capell\AIOrchestrator\Integrations\Authoring\Capabilities\GenerateContentCapabilityAction;
use Capell\AIOrchestrator\Integrations\Authoring\Capabilities\SuggestMetaDescriptionCapabilityAction;
use Capell\AIOrchestrator\Integrations\Authoring\Capabilities\SuggestTitleCapabilityAction;
use Capell\AIOrchestrator\Models\AIGenerationHistory;
use Capell\AIOrchestrator\Support\Ai\AiResponse;
use Capell\AIOrchestrator\Support\Ai\PrismProvider;
use Capell\AIOrchestrator\Support\Ai\PromptData;
use Capell\AIOrchestrator\Support\Ai\PromptRepository;
use Capell\AIOrchestrator\Tests\Support\PromptTokenCapture;
use Mockery\MockInterface;

/** Binds a stand-in provider that keeps the request and gives this answer. */
function authoringProvider(string $answer): PromptTokenCapture
{
    $capture = new PromptTokenCapture;
    app()->instance(PrismProvider::class, new class($capture, $answer) extends PrismProvider
    {
        public function __construct(private readonly PromptTokenCapture $capture, private readonly string $answer)
        {
            parent::__construct(['max_retries' => 1]);
        }

        public function chat(array $params): AiResponse
        {
            /** @var list<array{role: string, content: string}> $messages */
            $messages = $params['messages'];
            $this->capture->messages = $messages;

            return new AiResponse($this->answer, 1, 'test-model', 0.01, ['prompt_tokens' => 1, 'completion_tokens' => 0]);
        }
    });

    return $capture;
}

/** @param array<string, mixed> $options */
function authoringRun(string $capability, array $options): AIOrchestratorRunData
{
    return AIOrchestratorRunData::from([
        'moduleKey' => 'ai-authoring',
        'capabilityKey' => $capability,
        'prompt' => '',
        'context' => [
            'content' => 'Page body text',
            'keywords' => 'widgets, gadgets',
            'pageId' => 10,
            'pageType' => 'page',
            'languageId' => 1,
            'options' => $options,
        ],
        'actor' => null,
    ]);
}

beforeEach(function (): void {
    $this->mock(RecordAiGenerationAction::class, function (MockInterface $mock): void {
        $mock->shouldReceive('handle')->andReturn(new AIGenerationHistory);
    });
    app()->instance(PromptRepository::class, new PromptRepository([
        'title_generation' => ['system' => 'Titles', 'user_template' => '{{content}}|{{keywords}}|{{current_title}}', 'model' => 'test-model'],
        'meta_description' => ['system' => 'Descriptions', 'user_template' => '{{content}}|{{keywords}}', 'model' => 'test-model'],
        'content_generation' => ['system' => 'Content', 'user_template' => '{{content}}|{{keywords}}|{{current_title}}|{{target_length}}|{{refactor}}', 'model' => 'test-model'],
    ]));
});

it('asks for titles with the text, keywords and present title of the page, and gives back the titles', function (): void {
    $capture = authoringProvider("- First SEO Title\n- Second SEO Title");

    $titles = SuggestTitleCapabilityAction::run(authoringRun('suggest-title', ['current_title' => 'Old Title']));

    expect($titles)->toBe(['First SEO Title', 'Second SEO Title'])
        ->and($capture->messages[1]['content'])
        ->toContain(PromptData::block('content', 'Page body text'))
        ->toContain(PromptData::block('keywords', 'widgets, gadgets'))
        ->toContain(PromptData::block('current_title', 'Old Title'));
});

it('asks for descriptions with the text and keywords of the page, and gives back the descriptions', function (): void {
    $capture = authoringProvider("- Description one\n- Description two");

    $descriptions = SuggestMetaDescriptionCapabilityAction::run(authoringRun('suggest-meta-description', []));

    expect($descriptions)->toBe(['Description one', 'Description two'])
        ->and($capture->messages[1]['content'])
        ->toContain(PromptData::block('content', 'Page body text'))
        ->toContain(PromptData::block('keywords', 'widgets, gadgets'));
});

it('asks for content with the page and the chosen length, and gives back the written content', function (): void {
    $capture = authoringProvider('<p>Generated body</p>');

    $content = GenerateContentCapabilityAction::run(authoringRun('generate-content', ['current_title' => 'Old Title', 'target_length' => 800, 'refactor' => false]));

    expect($content)->toBe('<p>Generated body</p>')
        ->and($capture->messages[1]['content'])
        ->toContain(PromptData::block('content', 'Page body text'))
        ->toContain(PromptData::block('keywords', 'widgets, gadgets'))
        ->toContain(PromptData::block('current_title', 'Old Title'))
        ->toContain('|800|no');
});

it('names what the AI can write in the language of the reader', function (): void {
    app()->setLocale('de');
    $module = new AIAuthoringModule;
    $labels = array_map(static fn (AIOrchestratorCapabilityData $capability): string => $capability->label, $module->capabilities());

    expect($module->label())->toBe('Schreiben mit KI')
        ->and($labels)->toBe(['Titel vorschlagen', 'Inhalt erstellen', 'Meta-Beschreibung vorschlagen', 'Inhalt umschreiben']);
});
