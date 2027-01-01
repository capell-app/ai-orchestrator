# AI Orchestrator reference

<!-- prettier-ignore-start -->

Developer reference for `capell-app/ai-orchestrator`. Start with the [README](../README.md) for what the extension does and how to install it.

## Package Details

AI Orchestrator is an **Available** Capell package in the **Capell AI** product group. It ships as `capell-app/ai-orchestrator` and extends these surfaces: admin, console.

- Status: Available
- Tier: free
- Bundle: ai
- Composer package: `capell-app/ai-orchestrator`
- Namespace: `Capell\AIOrchestrator`
- Theme key: not applicable

## Technical Shape

### Service providers

- `Capell\AIOrchestrator\Providers\MigrationMetadataServiceProvider`
- `Capell\AIOrchestrator\Providers\AIOrchestratorServiceProvider`
- `RegistersAdminAssistant`
- `RegistersMediaAI`
- `RegistersSpendCaps`

### Config files

- `packages/ai-orchestrator/config/capell-ai-orchestrator.php`
- `packages/ai-orchestrator/config/capell-ai-spend-caps.php`
- `packages/ai-orchestrator/config/capell-media-ai.php`

### Migrations

- `packages/ai-orchestrator/database/migrations/2026_05_10_190870_02_create_ai_generation_histories_table.php`
- `packages/ai-orchestrator/database/migrations/2026_06_08_000001_add_cost_fields_to_ai_generation_histories_table.php`
- `packages/ai-orchestrator/database/migrations/2026_07_10_000001_add_site_id_to_ai_generation_histories_table.php`
- `packages/ai-orchestrator/database/migrations/2026_07_10_000002_create_ai_generation_requests_table.php`
- `packages/ai-orchestrator/database/migrations/2026_07_10_000003_encrypt_ai_generation_history_payloads.php`
- `packages/ai-orchestrator/database/migrations/2026_07_10_000003_encrypt_ai_generation_requests_table.php`
- `packages/ai-orchestrator/database/migrations/2026_07_20_000001_create_ai_managed_provider_calls_table.php`
- `packages/ai-orchestrator/database/migrations/2026_11_11_000002_index_ai_generation_histories_for_spend.php`

### Settings migrations

- `packages/ai-orchestrator/database/settings/2026_05_10_190871_01_create_ai-orchestrator_settings.php`
- `packages/ai-orchestrator/database/settings/2026_09_04_213000_01_encrypt_ai_orchestrator_api_key.php`
- `packages/ai-orchestrator/database/settings/2026_12_17_000001_01_move_spend_limits_into_ai_orchestrator_settings.php`
- `packages/ai-orchestrator/database/settings/2026_12_29_000001_01_leave_ai_models_that_openai_switches_off.php`

### Settings classes

- `AIOrchestratorSettings`
- `AIOrchestratorSettingsRepository`

### Models

- `AIGenerationHistory`
- `AiGenerationRequest`
- `ManagedProviderCall`

### Filament classes

- `HasAITabs`
- `AIOrchestratorCapabilityCatalogPage`
- `ConnectAiServicePage`
- `AIOrchestratorSettingsSchema`

### Livewire components

- `AdminAssistant`

### Extension contracts

- `AIOrchestratorModule`
- `AIOrchestratorPolicyGuardrail`
- `AIProviderCallGuard`
- `AiActionContextInterface`
- `AiCreatorContextInterface`
- `ProviderOutputValidator`
- `VersionedContract`

### Events

- `AIOrchestratorCapabilityRunRecorded`
- `AiGenerationCompleted`
- `AiGenerationFailed`
- `AiGenerationStarted`

### Listeners

- `LogAiGeneration`
- `NotifyAiFailure`

### Actions

- `AssertProviderCallAllowedAction`
- `BuildManagedProviderExecutionReceiptAction`
- `GeneratorPageContentAction`
- `PruneAiGenerationPayloadsAction`
- `RecordAiGenerationAction`
- `RewriteContentAction`
- `SuggestMetaDescriptionsAction`
- `SuggestPageTitlesAction`
- `ConnectAiServiceAction`
- `GenerateAiAssistantFieldsAction`
- `ListAIOrchestratorCapabilitiesAction`
- `AnswerPageQuestionAction`
- `AskAboutPageAction`
- `ReadPageAnswerAction`
- `StopPageQuestionAction`
- `QueueAiAssistantGenerationAction`
- `RegisterAIOrchestratorModuleAction`
- `ResolveAIOrchestratorRuntimeSettingsAction`
- `RunAIOrchestratorCapabilityAction`
- `TestAiServiceAction`

### Data objects

- `AIOrchestratorCapabilityData`
- `AIOrchestratorRunData`
- `AIOrchestratorRuntimeSettingsData`
- `AiGenerationInputData`
- `AiGenerationResultData`
- `ManagedProviderCallClaimData`
- `ManagedProviderExecutionReceiptData`
- `MeasuredUsageData`
- `ProviderAttemptEvidenceData`
- `ProviderCallAllowanceData`
- `ProviderCallAuthorizationData`
- `ProviderCallDenialData`
- `ProviderExecutionResultData`
- `ProviderIdempotencyHeaderData`
- `TerminalSettlementResultData`
- `UsableVersionAttachmentData`
- `ValidatedProviderOutputData`
- `AiAssistantGenerationData`
- `AiAssistantGenerationResultData`
- `AiServiceTestData`
- `PageAnswerData`
- `PageQuestionData`

### Jobs

- `AnswerPageQuestionJob`
- `RunAiAssistantGenerationJob`

### Command signatures

- `capell:ai-orchestrator:prune-generation-payloads`
- `media-ai:doctor-batch`
- `media-ai:restore-metadata`

### Scheduled commands

- `capell:ai-orchestrator:prune-generation-payloads (daily; package registered)`

### Console command classes

- `PruneAiGenerationPayloadsCommand`

### Manifest contributions

- `admin-page: Capell\AIOrchestrator\Manifest\AiOrchestratorAdminPageContribution`
- `admin-page: Capell\AiSpendCaps\Manifest\AiSpendCapsAdminPageContribution`
- `configurator: Capell\MediaAI\Manifest\MediaAIEditActionContribution`
- `console-command: Capell\AIOrchestrator\Manifest\AiOrchestratorPruneScheduleContribution`
- `console-command: Capell\MediaAI\Manifest\MediaAIBatchCommandContribution`
- `console-command: Capell\MediaAI\Manifest\MediaAIRestoreMetadataCommandContribution`
- `health-check: Capell\MediaAI\Manifest\MediaAIHealthContribution`
- `scheduled-job: Capell\AIOrchestrator\Manifest\AiOrchestratorPruneScheduleContribution`

### Health checks

- `Capell\AIOrchestrator\Health\AiOrchestratorHealthCheck`
- `Capell\AiSpendCaps\Health\AiSpendCapsHealthCheck`
- `Capell\MediaAI\Health\MediaAIHealthCheck`

### Blade views

- `packages/ai-orchestrator/resources/views/assistant/button.blade.php`
- `packages/ai-orchestrator/resources/views/assistant/forget.blade.php`
- `packages/ai-orchestrator/resources/views/assistant/mount.blade.php`
- `packages/ai-orchestrator/resources/views/assistant/panel.blade.php`
- `packages/ai-orchestrator/resources/views/assistant/script.blade.php`
- `packages/ai-orchestrator/resources/views/filament/pages/capability-catalog.blade.php`
- `packages/ai-orchestrator/resources/views/filament/pages/connect.blade.php`
- `packages/ai-orchestrator/resources/views/filament/pages/usage.blade.php`
- `packages/ai-orchestrator/resources/views/livewire/admin-assistant.blade.php`


## Data Model

- Required tables: `ai_generation_histories`, `ai_generation_requests`, `ai_managed_provider_calls`.
- Models: `AIGenerationHistory`, `AiGenerationRequest`, `ManagedProviderCall`.
- Core record references in migrations: `sites via site_id`, `languages via language_id`.
- Migration files: `2026_05_10_190870_02_create_ai_generation_histories_table.php`, `2026_06_08_000001_add_cost_fields_to_ai_generation_histories_table.php`, `2026_07_10_000001_add_site_id_to_ai_generation_histories_table.php`, `2026_07_10_000002_create_ai_generation_requests_table.php`, `2026_07_10_000003_encrypt_ai_generation_history_payloads.php`, `2026_07_10_000003_encrypt_ai_generation_requests_table.php`, `2026_07_20_000001_create_ai_managed_provider_calls_table.php`, `2026_11_11_000002_index_ai_generation_histories_for_spend.php`.
- Migration impact: run host migrations through the package install flow before opening package surfaces.
- Deletion/retention behaviour: retention is scheduled through `capell:ai-orchestrator:prune-generation-payloads` (daily; registered by the package provider).

<!-- prettier-ignore-end -->
