<?php

declare(strict_types=1);

namespace Capell\AIOrchestrator\Support\Admin;

use Capell\Admin\Contracts\Extenders\ResourceHeaderActionExtender;
use Capell\Admin\Filament\Resources\Pages\Pages\EditPage;
use Capell\AIOrchestrator\Actions\QueueAiAssistantGenerationAction;
use Capell\AIOrchestrator\Data\AiAssistantGenerationData;
use Capell\AIOrchestrator\Data\AIOrchestratorRuntimeSettingsData;
use Capell\AIOrchestrator\Enums\AiAssistantFieldEnum;
use Capell\AIOrchestrator\Enums\AiGenerationRequestStatus;
use Capell\AIOrchestrator\Enums\AiProviderProblem;
use Capell\AIOrchestrator\Exceptions\AiQueueMissingException;
use Capell\AIOrchestrator\Settings\AIOrchestratorSettings;
use Capell\AIOrchestrator\Support\Ai\AiConnection;
use Capell\AIOrchestrator\Support\Ai\AiProviderConfiguration;
use Capell\AIOrchestrator\Support\Ai\EditorText;
use Capell\AIOrchestrator\Support\Ai\PrismProvider;
use Capell\Core\Actions\Ai\RecordAiProvenanceAction;
use Capell\Core\Actions\ContentLocks\FindConflictingContentLockAction;
use Capell\Core\Data\Ai\AiProvenanceRecordData;
use Capell\Core\Enums\AiDisclosure;
use Capell\Core\Models\ContentLock;
use Filament\Actions\Action;
use Filament\Forms\Components\Checkbox;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\Placeholder;
use Filament\Forms\Components\Radio;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Actions;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Components\Wizard;
use Filament\Schemas\Components\Wizard\Step;
use Filament\Support\Icons\Heroicon;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;

final class AiAssistantPageResourceExtender implements ResourceHeaderActionExtender
{
    /**
     * Map of short capability keys to their per-capability prompt flag keys.
     *
     * @var array<string, string>
     */
    private const array CAPABILITY_FLAGS = [
        'title' => 'title_generation',
        'content' => 'content_generation',
        'meta' => 'meta_description',
    ];

    /**
     * Assistant field => the translation field Core records its provenance under.
     *
     * @var array<string, string>
     */
    private const array PROVENANCE_FIELDS = [
        'title' => 'title',
        'content' => 'content',
        'meta' => 'meta.description',
    ];

    public function supports(string $pageClass): bool
    {
        return $pageClass === EditPage::class;
    }

    /**
     * @return array<int, Action>
     */
    public function actions(): array
    {
        return [
            Action::make('ai-assistant')
                ->label(__('capell-ai-orchestrator::package.ai_assistant_action'))
                ->icon(Heroicon::OutlinedSparkles)
                ->slideOver()
                ->fillForm(fn (array $arguments, mixed $livewire): array => $this->prefillFromActiveTranslation($livewire))
                ->schema(fn (): array => $this->wizardSchema())
                ->action(function (array $data, mixed $livewire): void {
                    $this->applySelections($livewire, $data);
                })
                ->visible(fn (): bool => AiConnection::connected() && $this->anyCapabilityEnabled())
                ->disabled(fn (): bool => $this->providerProblems() !== [])
                ->tooltip(fn (): ?string => $this->unavailableReason()),
        ];
    }

    /**
     * @return array<int, Wizard>
     */
    private function wizardSchema(): array
    {
        return [
            Wizard::make([
                Step::make(__('capell-ai-orchestrator::package.ai_assistant_step_choose'))
                    ->schema([
                        Select::make('targetLanguageId')
                            ->label(__('capell-ai-orchestrator::package.ai_assistant_target_language'))
                            ->options(fn (mixed $livewire): array => $this->languageOptions($livewire))
                            ->default(fn (mixed $livewire): ?int => $this->defaultLanguageId($livewire))
                            ->required(),
                        CheckboxList::make('fields')
                            ->label(__('capell-ai-orchestrator::package.ai_assistant_fields'))
                            ->options($this->fieldOptions())
                            ->required()
                            ->minItems(1),
                    ]),

                Step::make(__('capell-ai-orchestrator::package.ai_assistant_step_inputs'))
                    ->schema([
                        Textarea::make('keywords')
                            ->label(__('capell-ai-orchestrator::package.ai_assistant_keywords'))
                            ->rows(2),
                        Radio::make('titleIncludeCurrent')
                            ->label(__('capell-ai-orchestrator::package.ai_assistant_title_include_current'))
                            ->boolean()
                            ->default(true)
                            ->visible(fn (Get $get): bool => in_array('title', $this->selectedFields($get), true)),
                        Checkbox::make('contentRefactor')
                            ->label(__('capell-ai-orchestrator::package.ai_assistant_content_refactor'))
                            ->visible(fn (Get $get): bool => in_array('content', $this->selectedFields($get), true)),
                        TextInput::make('contentTargetLength')
                            ->label(__('capell-ai-orchestrator::package.ai_assistant_content_target_length'))
                            ->numeric()
                            ->minValue(100)
                            ->maxValue(2000)
                            ->visible(fn (Get $get): bool => in_array('content', $this->selectedFields($get), true)),
                        Radio::make('metaIncludeCurrent')
                            ->label(__('capell-ai-orchestrator::package.ai_assistant_meta_include_current'))
                            ->boolean()
                            ->default(true)
                            ->visible(fn (Get $get): bool => in_array('meta', $this->selectedFields($get), true)),
                    ])
                    ->afterValidation(fn (Get $get, Set $set, mixed $livewire) => $this->suggest($get, $set, $livewire)),

                Step::make(__('capell-ai-orchestrator::package.ai_assistant_step_review'))
                    ->schema(fn (Get $get, mixed $livewire): array => [
                        ...$this->reviewComponents(
                            $this->generatedState($get),
                            $this->isMadeOfBlocks($livewire, $this->intOrNull($get('targetLanguageId'))),
                        ),
                        Actions::make([
                            Action::make('suggestAgain')
                                ->label(__('capell-ai-orchestrator::package.ai_assistant_suggest_again'))
                                ->icon(Heroicon::OutlinedArrowPath)
                                ->color('gray')
                                ->action(fn (Get $get, Set $set, mixed $livewire) => $this->suggest($get, $set, $livewire, again: true)),
                        ])->visible($this->hasSuggestions($this->generatedState($get))),
                    ]),
            ]),
        ];
    }

    /** Puts the suggestions for these choices in the review step. The same page text and choices give the same ones until somebody asks again. */
    private function suggest(Get $get, Set $set, mixed $livewire, bool $again = false): void
    {
        $shown = $this->generatedState($get);
        $generated = $this->generatePayload($this->inputsFromState($get), $livewire, $again);

        if ($generated !== [] && $generated === $shown) {
            return;
        }

        $set('generated', $generated);
        // The box is drawn after the form was filled, when a default no longer reaches it.
        $set('apply.content', is_string($generated['content'] ?? null) ? $generated['content'] : null);
    }

    /** @param  array<string, mixed>  $generated */
    private function hasSuggestions(array $generated): bool
    {
        return array_filter($generated, filled(...)) !== [];
    }

    /**
     * Map enabled short capability keys to their enum labels.
     *
     * @return array<string, string>
     */
    private function fieldOptions(): array
    {
        $options = [];

        foreach ($this->enabledFields() as $fieldKey) {
            $options[$fieldKey] = AiAssistantFieldEnum::from($fieldKey)->getLabel();
        }

        return $options;
    }

    /**
     * @return array<int, string>
     */
    private function selectedFields(Get $get): array
    {
        return $this->selectedFieldsFrom($get('fields'));
    }

    /**
     * @return array<int, string>
     */
    private function selectedFieldsFrom(mixed $fields): array
    {
        if (! is_array($fields)) {
            return [];
        }

        return array_values(array_filter($fields, is_string(...)));
    }

    /**
     * Normalise the Inputs-step form state into a plain array for generation.
     *
     * @return array<string, mixed>
     */
    private function inputsFromState(Get $get): array
    {
        return [
            'fields' => $this->selectedFields($get),
            'targetLanguageId' => $this->intOrNull($get('targetLanguageId')),
            'keywords' => is_string($get('keywords')) ? $get('keywords') : '',
            'titleIncludeCurrent' => $get('titleIncludeCurrent') === true,
            'contentRefactor' => $get('contentRefactor') === true,
            'contentTargetLength' => $this->intOrNull($get('contentTargetLength')),
            'metaIncludeCurrent' => $get('metaIncludeCurrent') === true,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function generatedState(Get $get): array
    {
        $generated = $get('generated');

        return is_array($generated) ? $generated : [];
    }

    /**
     * Adapt the Inputs-step form state and active translation into the Action's
     * pure input, run generation, and surface any per-field failures as
     * notifications. The wizard never aborts mid-generation.
     *
     * @param  array<string, mixed>  $inputs
     * @return array<string, mixed>
     */
    private function generatePayload(array $inputs, mixed $livewire, bool $again): array
    {
        $targetLanguageId = $this->intOrNull($inputs['targetLanguageId'] ?? null);

        $sourceTranslation = $targetLanguageId !== null
            ? $this->translationStateForLanguage($livewire, $targetLanguageId)
            : null;

        $record = $this->resolveRecord($livewire);
        $pageKey = $record?->getKey();

        try {
            $request = QueueAiAssistantGenerationAction::run(new AiAssistantGenerationData(
                fields: $this->selectedFieldsFrom($inputs['fields'] ?? null),
                content: EditorText::from($sourceTranslation['content'] ?? null),
                currentTitle: $this->stringFrom($sourceTranslation, 'title'),
                keywords: is_string($inputs['keywords'] ?? null) ? $inputs['keywords'] : '',
                pageId: is_int($pageKey) || is_string($pageKey) ? $pageKey : null,
                pageType: $record?->getMorphClass(),
                siteId: $this->intOrNull($record?->getAttribute('site_id')),
                languageId: $targetLanguageId ?? 0,
                titleIncludeCurrent: ($inputs['titleIncludeCurrent'] ?? false) === true,
                contentRefactor: ($inputs['contentRefactor'] ?? false) === true,
                contentTargetLength: $this->intOrNull($inputs['contentTargetLength'] ?? null),
                metaIncludeCurrent: ($inputs['metaIncludeCurrent'] ?? false) === true,
                actor: Auth::user(),
                currentMeta: $this->stringFrom(is_array($sourceTranslation['meta'] ?? null) ? $sourceTranslation['meta'] : null, 'description'),
            ), $again);
        } catch (AiQueueMissingException $aiQueueMissingException) {
            Notification::make()
                ->title(__('capell-ai-orchestrator::package.ai_assistant_not_asked'))
                ->body($aiQueueMissingException->getMessage())
                ->danger()
                ->persistent()
                ->send();

            return [];
        }

        if ($request->status === AiGenerationRequestStatus::Completed) {
            $generated = $request->generated ?? [];

            // There is nothing to keep, so the next time somebody presses Next the service is asked again.
            if (! $this->hasSuggestions($generated)) {
                $request->update(['expires_at' => now()]);
            }

            foreach ($request->failures ?? [] as $message) {
                Notification::make()
                    ->title(__('capell-ai-orchestrator::package.ai_assistant_generation_failed'))
                    ->body($message)
                    ->danger()
                    ->send();
            }

            return $generated;
        }

        if ($request->status === AiGenerationRequestStatus::Failed) {
            Notification::make()
                ->title(__('capell-ai-orchestrator::package.ai_assistant_generation_failed'))
                ->body($request->error_message)
                ->danger()
                ->send();

            return [];
        }

        Notification::make()
            ->title(__('capell-ai-orchestrator::package.ai_assistant_generation_queued'))
            ->body(__('capell-ai-orchestrator::package.ai_assistant_generation_queued_body'))
            ->info()
            ->send();

        return [];
    }

    /**
     * Build the Review-step components from the generated payload: a Radio of
     * options for title/meta, and an editable preview for content.
     *
     * @param  array<string, mixed>  $generated
     * @return array<int, Placeholder|Radio|Textarea>
     */
    private function reviewComponents(array $generated, bool $madeOfBlocks): array
    {
        $components = [];

        $titleOptions = $this->stringList($generated['title'] ?? null);

        if ($titleOptions !== []) {
            $components[] = Radio::make('apply.title')
                ->label(__('capell-ai-orchestrator::package.ai_assistant_review_title'))
                ->options($titleOptions);
        }

        $content = $generated['content'] ?? null;

        if (is_string($content) && $content !== '') {
            $components[] = Textarea::make('apply.content')
                ->label(__('capell-ai-orchestrator::package.ai_assistant_review_content'))
                ->helperText($madeOfBlocks
                    ? __('capell-ai-orchestrator::package.ai_assistant_review_content_blocks')
                    : __('capell-ai-orchestrator::package.ai_assistant_review_content_replaces'))
                ->rows(8);
        }

        $metaOptions = $this->stringList($generated['meta'] ?? null);

        if ($metaOptions !== []) {
            $components[] = Radio::make('apply.meta')
                ->label(__('capell-ai-orchestrator::package.ai_assistant_review_meta'))
                ->options($metaOptions);
        }

        if ($components === []) {
            $components[] = Placeholder::make('review_empty')
                ->content(__('capell-ai-orchestrator::package.ai_assistant_review_empty'));
        }

        return $components;
    }

    /**
     * @return array<string, string>
     */
    private function stringList(mixed $values): array
    {
        if (! is_array($values)) {
            return [];
        }

        $options = [];

        foreach ($values as $value) {
            if (is_string($value) && $value !== '') {
                $options[$value] = $value;
            }
        }

        return $options;
    }

    /**
     * Write the reviewed selections back into the target translation's form
     * state, resolved by language id (never by tab position).
     *
     * @param  array<string, mixed>  $formState
     */
    private function applySelections(mixed $livewire, array $formState): void
    {
        $targetLanguageId = $this->intOrNull($formState['targetLanguageId'] ?? null);
        $translationKey = $targetLanguageId === null
            ? null
            : $this->translationKeyForLanguage($livewire, $targetLanguageId);

        if ($translationKey === null || ! is_object($livewire) || ! isset($livewire->data) || ! is_array($livewire->data)) {
            Notification::make()
                ->title(__('capell-ai-orchestrator::package.ai_assistant_apply_no_translation'))
                ->danger()
                ->send();

            return;
        }

        // Another editor's lock: apply nothing and record no provenance, the same refusal a save gets. Without this the
        // text still lands in the open form and a review request is written against a page someone else is editing.
        if ($this->isHeldByAnotherEditor($this->resolveRecord($livewire))) {
            Notification::make()
                ->title(__('capell-admin::message.content_lock_read_only'))
                ->danger()
                ->send();

            return;
        }

        $selectedFields = $this->selectedFieldsFrom($formState['fields'] ?? null);
        $apply = is_array($formState['apply'] ?? null) ? $formState['apply'] : [];
        $data = $livewire->data;
        $appliedCount = 0;
        $appliedFields = [];

        foreach ([
            'title' => "translations.{$translationKey}.title",
            'content' => "translations.{$translationKey}.content",
            'meta' => "translations.{$translationKey}.meta.description",
        ] as $field => $path) {
            if (! in_array($field, $selectedFields, true)) {
                continue;
            }

            $value = $apply[$field] ?? null;

            if (! is_string($value) || $value === '') {
                continue;
            }

            // One piece of text would take the place of every block of the page.
            if ($field === 'content' && $this->isMadeOfBlocks($livewire, $targetLanguageId)) {
                continue;
            }

            data_set($data, $path, $value);
            $appliedFields[] = $field;
            $appliedCount++;
        }

        $livewire->data = $data;
        $this->recordProvenance($this->resolveRecord($livewire), $appliedFields, $targetLanguageId);

        Notification::make()
            ->title(trans_choice('capell-ai-orchestrator::package.ai_assistant_applied', $appliedCount, ['count' => $appliedCount]))
            ->success()
            ->send();
    }

    private function isHeldByAnotherEditor(?Model $record): bool
    {
        $user = Auth::user();

        return $record instanceof Model
            && $record->exists
            && $user instanceof Authenticatable
            && FindConflictingContentLockAction::run($record, $user) instanceof ContentLock;
    }

    /**
     * Mark each applied field as AI-generated on the page, so Core holds the page back
     * from publishing until a person has reviewed it. Recorded when the text enters the
     * editor rather than on save: an unsaved apply can leave a review request behind,
     * but a saved one can never go public unreviewed.
     *
     * @param  list<string>  $fields
     */
    private function recordProvenance(?Model $record, array $fields, ?int $languageId): void
    {
        if (! $record instanceof Model || ! $record->exists || $fields === [] || $languageId === null) {
            return;
        }

        $actorId = Auth::id();
        $provider = resolve(AIOrchestratorRuntimeSettingsData::class)->provider['provider'] ?? null;
        $model = resolve(PrismProvider::class)->model();

        foreach ($fields as $field) {
            RecordAiProvenanceAction::run(new AiProvenanceRecordData(
                pageable: $record,
                field: self::PROVENANCE_FIELDS[$field],
                disclosure: AiDisclosure::Generated,
                languageId: $languageId,
                capability: 'ai-orchestrator.assistant.' . $field,
                provider: is_string($provider) && $provider !== '' ? $provider : null,
                model: $model,
                actorId: is_numeric($actorId) ? (int) $actorId : null,
            ));
        }
    }

    /**
     * Resolve the translations-repeater item key (UUID) whose language_id
     * matches the requested language, or null when none match.
     */
    private function translationKeyForLanguage(mixed $livewire, int $languageId): ?string
    {
        foreach ($this->translationsState($livewire) as $key => $translation) {
            if (is_array($translation) && $this->intOrNull($translation['language_id'] ?? null) === $languageId) {
                return (string) $key;
            }
        }

        return null;
    }

    /**
     * @return array<array-key, mixed>|null
     */
    private function translationStateForLanguage(mixed $livewire, int $languageId): ?array
    {
        foreach ($this->translationsState($livewire) as $translation) {
            if (is_array($translation) && $this->intOrNull($translation['language_id'] ?? null) === $languageId) {
                return $translation;
            }
        }

        return null;
    }

    private function isMadeOfBlocks(mixed $livewire, ?int $languageId): bool
    {
        return $languageId !== null
            && EditorText::isMadeOfBlocks($this->translationStateForLanguage($livewire, $languageId)['content'] ?? null);
    }

    /**
     * @param  array<array-key, mixed>|null  $source
     */
    private function stringFrom(?array $source, string $key): string
    {
        $value = $source[$key] ?? null;

        return is_string($value) ? $value : '';
    }

    private function intOrNull(mixed $value): ?int
    {
        return is_numeric($value) ? (int) $value : null;
    }

    /**
     * Build the target-language options from the edited page's translations.
     *
     * @return array<int, string>
     */
    private function languageOptions(mixed $livewire): array
    {
        $record = $this->resolveRecord($livewire);

        if (! $record instanceof Model) {
            return [];
        }

        $options = [];

        foreach ($this->translationsOf($record) as $translation) {
            $options[$this->languageIdOf($translation)] = $this->languageName($translation);
        }

        return $options;
    }

    /**
     * Resolve the default target language: the active tab, else the default
     * language translation, else the first available translation.
     */
    private function defaultLanguageId(mixed $livewire): ?int
    {
        $activeLanguageId = $this->activeTranslationLanguageId($livewire);

        if ($activeLanguageId !== null) {
            return $activeLanguageId;
        }

        $record = $this->resolveRecord($livewire);

        if (! $record instanceof Model) {
            return null;
        }

        $firstLanguageId = null;

        foreach ($this->translationsOf($record) as $translation) {
            $languageId = $this->languageIdOf($translation);
            $firstLanguageId ??= $languageId;

            $language = $translation->getAttribute('language');

            if (is_object($language) && ($language->default ?? false) === true) {
                return $languageId;
            }
        }

        return $firstLanguageId;
    }

    private function languageIdOf(Model $translation): int
    {
        $languageId = $translation->getAttribute('language_id');

        return is_scalar($languageId) ? (int) $languageId : 0;
    }

    /**
     * @return array<int, Model>
     */
    private function translationsOf(Model $record): array
    {
        $translations = $record->getAttribute('translations');

        if (! $translations instanceof Collection) {
            return [];
        }

        return array_values(array_filter(
            $translations->all(),
            static fn (mixed $translation): bool => $translation instanceof Model,
        ));
    }

    /**
     * Best-effort prefill: the active translation's language and keywords.
     *
     * @return array<string, mixed>
     */
    private function prefillFromActiveTranslation(mixed $livewire): array
    {
        $activeLanguageId = $this->activeTranslationLanguageId($livewire) ?? $this->defaultLanguageId($livewire);

        $keywords = '';
        $translations = $this->translationsState($livewire);
        $activeTranslation = $this->activeTranslationState($livewire, $translations);

        if ($activeTranslation !== null) {
            $meta = $activeTranslation['meta'] ?? null;
            $metaKeywords = is_array($meta) ? ($meta['keywords'] ?? null) : null;
            $keywords = is_string($metaKeywords) ? $metaKeywords : '';
        }

        return [
            'targetLanguageId' => $activeLanguageId,
            'keywords' => $keywords,
            // A form that is filled does not use the defaults of its fields.
            'titleIncludeCurrent' => true,
            'metaIncludeCurrent' => true,
        ];
    }

    /**
     * Resolve the language_id of the currently active translation tab from
     * the EditPage form state.
     */
    private function activeTranslationLanguageId(mixed $livewire): ?int
    {
        $translations = $this->translationsState($livewire);
        $activeTranslation = $this->activeTranslationState($livewire, $translations);

        if ($activeTranslation === null) {
            return null;
        }

        $languageId = $activeTranslation['language_id'] ?? null;

        return is_scalar($languageId) ? (int) $languageId : null;
    }

    /**
     * @param  array<string, mixed>  $translations
     * @return array<array-key, mixed>|null
     */
    private function activeTranslationState(mixed $livewire, array $translations): ?array
    {
        if ($translations === []) {
            return null;
        }

        if (! is_object($livewire) || ! isset($livewire->activeTab) || ! is_int($livewire->activeTab)) {
            return null;
        }

        $activeTab = $livewire->activeTab;

        // activeTab is a 1-indexed tab position over the translations repeater
        // (RepeaterTabs). Map it positionally to the item key, but never coerce
        // an out-of-range tab onto the first translation — return null so the
        // caller falls back to the default-language translation instead.
        if ($activeTab < 1) {
            return null;
        }

        $translationKeys = array_keys($translations);
        $activeKey = $translationKeys[$activeTab - 1] ?? null;

        if ($activeKey === null) {
            return null;
        }

        $activeTranslation = $translations[$activeKey] ?? null;

        return is_array($activeTranslation) ? $activeTranslation : null;
    }

    /**
     * @return array<string, mixed>
     */
    private function translationsState(mixed $livewire): array
    {
        if (! is_object($livewire) || ! isset($livewire->data) || ! is_array($livewire->data)) {
            return [];
        }

        $translations = $livewire->data['translations'] ?? null;

        return is_array($translations) ? $translations : [];
    }

    private function resolveRecord(mixed $livewire): ?Model
    {
        if (! is_object($livewire) || ! method_exists($livewire, 'getRecord')) {
            return null;
        }

        $record = $livewire->getRecord();

        return $record instanceof Model ? $record : null;
    }

    private function languageName(Model $translation): string
    {
        $language = $translation->getAttribute('language');

        if (is_object($language)) {
            if (method_exists($language, 'getLabel')) {
                return (string) $language->getLabel();
            }

            if (isset($language->name) && is_scalar($language->name)) {
                return (string) $language->name;
            }
        }

        return (string) $this->languageIdOf($translation);
    }

    /**
     * Return the short capability keys whose per-capability prompt flag is enabled.
     *
     * @return array<int, string>
     */
    private function enabledFields(): array
    {
        $prompts = resolve(AIOrchestratorSettings::class)->prompts;

        $enabledFields = [];

        foreach (self::CAPABILITY_FLAGS as $fieldKey => $flagKey) {
            if (isset($prompts[$flagKey]) && $prompts[$flagKey] === true) {
                $enabledFields[] = $fieldKey;
            }
        }

        return $enabledFields;
    }

    /** @return list<AiProviderProblem> */
    private function providerProblems(): array
    {
        return new AiProviderConfiguration(resolve(AIOrchestratorRuntimeSettingsData::class))->problems();
    }

    private function unavailableReason(): ?string
    {
        $problems = $this->providerProblems();

        return $problems === []
            ? null
            : (string) __('capell-ai-orchestrator::package.assist_unavailable', ['problems' => implode(' ', array_map(static fn (AiProviderProblem $problem): string => $problem->message(), $problems))]);
    }

    private function anyCapabilityEnabled(): bool
    {
        return $this->enabledFields() !== [];
    }
}
