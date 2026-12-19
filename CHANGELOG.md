# Changelog

All notable changes to `capell-app/ai-orchestrator` will be documented in this file.

## Unreleased

- AI settings now open from the Extensions screen: find AI Orchestrator and choose Manage, then Settings. The form saves again when the request-rate limit is set, and switching a feature off keeps its prompt wording.
- AI Orchestrator's menu item now sits under Extensions in the Settings menu, and no longer disappears when another package hides its own page.
- AI spending limits and the AI usage page are now part of AI Orchestrator and free. `capell-app/ai-spend-caps` is replaced by this package through Composer `replace`. The monthly budget, daily limit, hard stop and warning email move to the AI settings screen, and `capell:upgrade` carries over the limits of a site that had the package turned on. AI usage is now a tab beside the capability catalogue. The `Capell\AiSpendCaps` classes, the `View:AiUsagePage` permission and the `capell-ai-spend-caps` config file are unchanged, except that `SpendCapSettings` now reads the AI Orchestrator settings and can no longer be saved itself, and the translations moved to `capell-ai-orchestrator::spend-caps`.
- Media AI image editing is now part of AI Orchestrator and free. `capell-app/media-ai` is replaced by this package through Composer `replace`, so installed sites upgrade without changing their configuration: the `Capell\MediaAI` classes, the `media-ai:*` commands, the `capell-media-ai` config file and its environment variables are unchanged. A Media AI checkbox on the AI settings screen switches the Doctor image button on or off; it is on by default and stays unavailable until an image-editing service is connected.
- Managed provider calls, used by AI Creator website generation and editor drafts, now add their tokens to the AI generation history, so the spending limits count them towards the monthly budget and daily limit. Code that calls `authorizedChat()` must not record the same call again.
- The AI Assistant no longer applies generated text, or records AI-content review requests, on a page another editor currently has locked; it shows the page's lock message and changes nothing, as a save does.
- Removed producer-owned pricing, spend reservation, release, and cost-estimation APIs. Managed execution now relies exclusively on caller-issued non-financial allowances and opaque reservation evidence.
- Published the provider-neutral managed-provider contract v1 inventory for call authorization, idempotency, bounded allowance and deadline enforcement, execution classification, exact provider-reported usage, validated output, usable Website Version attachment, and terminal settlement results.
- Advertised `managed-provider-contract-v1` in package catalogue metadata for exact consumer capability checks.

### 2.0 migration

- Remove calls to `AiSpendGuard`, `AiSpendReservationData`, `AssertAiModelPriceConfiguredAction`, `AssertAiRequestBudgetAction`, and `EstimateAiGenerationCostAction`.
- Move financial authorisation and settlement to the consuming application. Pass only caller-issued execution allowances and opaque `reservation_reference` evidence to managed provider calls.
- Stop treating legacy `ai_generation_histories.cost_micros` and `cost_currency` columns as live producer-owned cost authority. They remain in historical schemas only for upgrade compatibility.

- Prepared package metadata and documentation for ongoing Capell 0.0.x package work.
