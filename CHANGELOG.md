# Changelog

All notable changes to `capell-app/ai-orchestrator` will be documented in this file.

## Unreleased

- Managed provider calls, used by AI Creator website generation and editor drafts, now add their tokens to the AI generation history, so AI Spend Caps counts them towards the monthly budget and daily limit. Code that calls `authorizedChat()` must not record the same call again.
- The AI Assistant no longer applies generated text, or records AI-content review requests, on a page another editor currently has locked; it shows the page's lock message and changes nothing, as a save does.
- Removed producer-owned pricing, spend reservation, release, and cost-estimation APIs. Managed execution now relies exclusively on caller-issued non-financial allowances and opaque reservation evidence.
- Published the provider-neutral managed-provider contract v1 inventory for call authorization, idempotency, bounded allowance and deadline enforcement, execution classification, exact provider-reported usage, validated output, usable Website Version attachment, and terminal settlement results.
- Advertised `managed-provider-contract-v1` in package catalogue metadata for exact consumer capability checks.

### 2.0 migration

- Remove calls to `AiSpendGuard`, `AiSpendReservationData`, `AssertAiModelPriceConfiguredAction`, `AssertAiRequestBudgetAction`, and `EstimateAiGenerationCostAction`.
- Move financial authorisation and settlement to the consuming application. Pass only caller-issued execution allowances and opaque `reservation_reference` evidence to managed provider calls.
- Stop treating legacy `ai_generation_histories.cost_micros` and `cost_currency` columns as live producer-owned cost authority. They remain in historical schemas only for upgrade compatibility.

- Prepared package metadata and documentation for ongoing Capell 0.0.x package work.
