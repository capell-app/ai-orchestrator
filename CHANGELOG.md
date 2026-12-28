# Changelog

All notable changes to `capell-app/ai-orchestrator` will be documented in this file.

## Unreleased

- Questions about a page: `AskAboutPageAction`, `ReadPageAnswerAction` and `StopPageQuestionAction` are what the assistant of the page editor uses. With `words` in the question, the answer can give new words for them, and for nothing else on the page. A question is asked once and never repeated by itself, counts towards the spending limits, and needs a queue worker. The question, the page's words and the answer are kept encrypted only until the answer is read, and for a day at most.
- **Check your AI budget.** The page editor's assistant needs a monthly budget above 0, unless the service is free. Where a key is set and the budget is 0, the AI settings say so and offer 10. Nothing is changed until you save. The other AI features work as before.
- A queue worker that is running stops using an API key as soon as it is removed or changed in the AI settings. Before, it used the old key until it was restarted.
- An answer that was charged for and lost counts towards the spending limits: one that took too long, was refused or was not in the shape asked for. Its length is estimated. The words of such an answer no longer go into the log.
- `PrismProvider::chat()` takes `max_attempts`, and `keep_answer` set to `false` for an answer that must not be stored.
- The permission of the capability catalogue, `View:AIOrchestratorCapabilityCatalogPage`, is declared, so the review before installing the package names it.
- The AI Assistant of the page editor now gets the text of the page, marked as material and never as instructions, with hidden characters taken out. Its "Generated content" box shows the text that was written, and text is never put in the place of a page's blocks.
- More ways to write a contact detail are hidden from the AI provider: `030/1234567`, `+49 711 / 123456`, a number with a non-breaking space or a line break in it, and addresses such as `info@müller.de`. The provider is asked to keep placeholders as they are, and one it changes, such as `[Telefon-1]`, still gets the real detail back.
- AI text now has the real email addresses and phone numbers in it, never a placeholder such as `[phone-1]`. They are still hidden from the provider. The "Put the originals back in the result" setting and the `prism.restore_redacted_output` config key are gone. The log line for finished AI text no longer holds the start of the text.
- The capability catalogue opens only for people with its own permission, for those who may see AI usage and for global administrators. Before, everybody who could sign in to the admin could read it.
- Typing a site's first API key on the AI settings screen fills in a monthly budget of 10 in the configured currency (US dollars by default), shown before you save. A budget that is already set stays, and so does "no limit" on a site that has a key.
- An answer that is cut off at the length limit now counts towards the spend limits, because the provider charges for it. This includes structured answers from Gemini models that think first. OpenAI's tokens, and those of such a Gemini answer, are estimated. It is no longer asked for a second time.
- A phone number is hidden without the digits beside it, such as opening hours or a year before or after it, and two numbers in a row are hidden one by one. An email address or phone number at the start of a line in an AI Creator brief is hidden whole and comes back exactly as typed.
- A request that is too long is refused with a message, and nothing is sent or paid for. Before, its end was cut off without a word. The limit (`prism.max_prompt_chars`) is now 60,000 characters instead of 32,000.
- `PrismProvider::chat()` and `authorizedChat()` now send earlier `assistant` messages. Before, they were left out.
- An AI answer is kept for a retry for ten minutes (`cache.ttl`), not a day.
- AI commands now check the person's permission. A command that does not state its `requiredAbility` is refused, except in an internal run with no person. The writing commands need permission to change the page, or to create pages on the site. Upgrading: a package that registers its own AI commands sets `requiredAbility` on each.
- When the same request for AI text is retried by itself, the stored answer is used and not paid for again, under Laravel's default cache setting (`cache.serializable_classes` set to `false`). Before, the stored answer could not be read and the provider was asked each time.
- The suggestions of the AI Assistant stay until you choose **Suggest again** or the text of the page changes, so going back and forth is not paid for twice. What you changed in them stays too. Code that calls `PrismProvider::chat()` for a person passes `ask_id`, new for each time they ask.
- An AI answer is stored only when it is complete: the provider finished it, it is not empty, and it fits the schema that was asked for. An answer that was cut off, filtered or failed is no longer given to the next request.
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
