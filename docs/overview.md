# AI Orchestrator

<!-- prettier-ignore-start -->

Set up an AI service once and the AI Assistant button on the page editing screen is ready to use. An editor picks the fields, adds a few keywords and keeps working while titles, meta descriptions or body text are drafted in the background. Nothing reaches the live site until the editor reviews a suggestion and saves the page.

AI Orchestrator is the shared setup behind that button. An administrator picks the AI service, adds your own key and lists the models allowed. They also set a brand voice with a tone, words to avoid and examples.

You can set one monthly budget that covers every site and a daily limit for each person. Once either is used up, further AI requests stop, and one email a month warns you before that. An AI usage page shows where the money went. All figures are estimates.

You need your own account with an AI service, or a self-hosted Ollama, and the site's background processing has to be running. By default, emails and phone numbers are swapped for placeholders before text is sent and put back afterwards, but names and addresses are not. What comes back is a set of title and description options to choose from and a content draft to edit, in the language version the editor picked.

## What it does

A shared AI capability registry and execution contract for Capell packages, designed for governed prompts and package-owned AI workflows.

AI Orchestrator provides the shared AI capability layer used by other Capell packages, such as AI Creator, Blog, Layout Builder, SEO Checks, and Translation Manager. Those packages own the editor-facing actions that create, suggest, or apply content.

Image editing is part of AI Orchestrator. A switch on the AI settings screen turns on a Doctor image button on a photo's edit page, which improves, cuts out, restores or enlarges the image and saves the result beside the original. See [Using image editing](media-ai-admin-guide.md) and, for developers, [Image editing extension points](media-ai-extension-contracts.md). The older `capell-app/media-ai` package is replaced by this one, so existing installs keep working.

Its marketplace diagram is explicitly labelled as illustrative Beta contract artwork, not a product-screen claim.

## Where to review it

Go to **Settings > AI Orchestrator** to open the **AI Orchestrator Capability Catalogue**. This is a review screen, not a content-generation tool: it lists the AI modules and capabilities currently registered by installed packages, together with each capability's approval level, required ability, and underlying action.

Use it when an AI feature is unexpectedly unavailable, when checking what an installed package contributes, or when your developer is reviewing permissions and approval boundaries. It does not run a capability, change its approval level, or approve generated content.

## AI usage and spending limits

Open the **AI usage** tab beside the catalogue to see estimated spend for the month by AI task, person and site. People need the AI usage permission to see it.

Set the limits on the AI settings screen: open Extensions, find AI Orchestrator and choose Manage, then Settings. The monthly budget covers every site and the daily limit applies to each person, both in the currency your developer configured. Zero means no limit. When you type a site's first key on that screen, the monthly budget is filled in as 10, and you can change it before you save. A key set in the server's configuration fills in nothing, so set the limit yourself. The assistant in the page editor stays hidden until there is a monthly budget, and the settings screen says so. The warning percentage and email address control the one email sent each month. Turn off the hard stop to keep the warning and the usage page without blocking requests.

- Every request a Capell package sends to your AI provider is checked, including images.
- Costs are estimates from the text each request used and a price list in the configuration, so they can differ from your provider's invoice. Images are checked against the limits but are not priced.
- A refused request leaves content unchanged and tells the person which limit applied.

The older `capell-app/ai-spend-caps` package is replaced by this one. Saved limits move across when the site runs `capell:upgrade`.

## Settings

The central AI settings surface controls the shared model, request-rate limit, and prompt templates for title, meta-description, and content generation. Change these only if you are responsible for the site's AI configuration; package-specific AI buttons and their generated content remain in the package that provides them.

The host must also have working provider credentials, an asynchronous queue worker, and the application scheduler. The spending limits above are estimates that stop requests. Financial authorisation and settlement belong to the consuming application; this package accepts only opaque authorisation evidence and non-financial execution allowances.

Developers integrating hosted calls should use the versioned types in [Managed provider contract v1](managed-provider-contract-v1.md). Do not pass wallet, journal, price, entitlement, refund, or balance models into AI Orchestrator.

## Processing, failures, and privacy

- Identical assistant requests share one durable queued request instead of sending duplicate provider calls. A stalled request can be queued again after five minutes.
- A generation job can run three times and has a 120-second timeout. A failure leaves the edited content unchanged and sends the requesting user a database notification; check the queue and provider configuration before trying again.
- Rate limits and caller-issued execution allowances can stop a request before content is generated. Raising a limit does not approve or publish any previous output.
- Prompts, unpublished content, generated results, and stored error details are encrypted in the database.
- Generation requests expire after one day. A daily scheduled task removes expired requests and clears detailed generation-history payloads after the configured retention window, which defaults to 30 days. Aggregate token, duration, and failure fields remain available for audit reporting.

## Good to know

- Use **AI Creator** and other AI actions from the package where you are editing content; this catalogue is for visibility into the registered capabilities.
- If AI features stop working across packages, review the catalogue and ask a developer to check the shared AI configuration and provider credentials.
- Generated AI output still follows the approval and editing flow of the package that requested it.

---

For developers: see the [README](../README.md).

<!-- prettier-ignore-end -->
