<?php

declare(strict_types=1);

use Capell\AIOrchestrator\Actions\Ai\GeneratorPageContentAction;

return [
    'retention' => [
        'generation_payload_days' => (int) env('CAPELL_AI_ORCHESTRATOR_GENERATION_PAYLOAD_DAYS', 30),
    ],
    'prism' => [
        'provider' => env('AI_PROVIDER', 'openai'),
        // Used when the AI settings name no model. Empty: the recommended model of the provider.
        'model' => env('AI_MODEL'),
        'max_retries' => 3,
        'retry_delay_ms' => 500,
        'timeout_seconds' => 30,
        'connect_timeout_seconds' => 5,
        // The most characters one request may hold, with its instructions. A longer one is refused, never cut.
        'max_prompt_chars' => 60_000,
        'require_queue_for_web' => true,
        'max_tokens' => 4096,
        // When not empty, only these models can be called. Add EU-hosted model names here to keep data in the EU.
        'allowed_models' => [],
        // Emails and phone numbers are masked in every provider request, and put back in the answer.
        // Sites listed here are sent unmasked.
        'redact_personal_data' => true,
        'redaction_disabled_site_ids' => [],
        'image_provider' => env('AI_IMAGE_PROVIDER', 'openai'),
        // Empty means the recommended model.
        'image_model' => env('AI_IMAGE_MODEL'),
        'image_size' => env('AI_IMAGE_SIZE', '1024x1024'),
        // low, medium, high, xhigh or max. A better picture costs more: https://developers.openai.com/api/docs/guides/image-generation
        'image_quality' => env('AI_IMAGE_QUALITY', 'medium'),
    ],
    'queue' => [
        'connection' => env('AI_QUEUE_CONNECTION'),
        // Empty means the ordinary queue, which every worker looks after. A name of its own needs a worker for it.
        'name' => env('AI_QUEUE_NAME'),
    ],
    'prompts' => [
        'title_generation' => [
            'system' => 'You are a helpful ai-orchestrator that writes concise, SEO-friendly page titles.',
            'user_template' => 'Generate a compelling page title for the following content: {{content}}. Current title: {{current_title}}. Keywords: {{keywords}}. Limit to 70 characters.',
        ],
        'meta_description' => [
            'system' => 'You are a helpful ai-orchestrator that writes accurate and engaging meta descriptions.',
            'user_template' => 'Write an SEO meta description (max 160 characters) for: {{content}}. Keywords: {{keywords}}.',
        ],
        'content_generation' => [
            'system' => 'You are a helpful ai-orchestrator that writes engaging, accessible, and SEO-friendly HTML page content. Prefer short paragraphs, meaningful headings (h2/h3), and occasional lists. Keep tone friendly and informative.',
            'user_template' => 'Generate or refactor content. Title: {{current_title}}. Keywords: {{keywords}}. Existing content: {{content}}. Target length: {{target_length}} words. Refactor existing: {{refactor}}. Output clean HTML only (paragraphs, h2/h3 headings, lists). Include a concise call to action where appropriate. Avoid scripts, styles, iframes, and external links.',
        ],
        'rewrite_content' => [
            'system' => 'You are a careful copy editor. You rewrite the supplied text as asked and change nothing else. Keep the meaning, the facts, and the language of the original. Output clean HTML only (paragraphs, headings and lists that were already there).',
            'user_template' => 'Task: {{mode}}. Extra instruction: {{instruction}}. Text to rewrite: {{content}}. Avoid scripts, styles, iframes, and external links.',
        ],
        'ai_content_brief' => [
            'system' => <<<'PROMPT'
You are an expert SEO content strategist. Create a practical content brief for a CMS editor.

Rules:
- Respond with JSON only. Do not wrap the JSON in markdown.
- Never rewrite or publish page content.
- Use the supplied page, site, language, and SEO report fields as your source of truth.
- Prioritise gaps, headings, FAQs, schema, internal links, and metadata alternatives that address the report.
- Keep suggestions specific, concise, and safe for a human editor to review.

Return this exact JSON object shape:
{
  "contentAngle": "string",
  "missingTopics": ["string"],
  "suggestedHeadings": ["string"],
  "faqIdeas": ["string"],
  "schemaOpportunities": ["string"],
  "internalLinks": ["string"],
  "metaTitleAlternatives": ["string"],
  "metaDescriptionAlternatives": ["string"]
}
PROMPT,
            'user_template' => <<<'PROMPT'
Page:
{{page}}

Site:
{{site}}

Language:
{{language}}

SEO report fields:
{{report}}

Generate the JSON content brief now.
PROMPT,
            'temperature' => 0.3,
            'max_tokens' => 1800,
        ],
        'ai_creator_layout' => [
            'system' => <<<'PROMPT'
You are an expert CMS content architect. Your job is to propose a structured page layout composed of named section types.

RULES:
- Propose sections as a JSON array only — no prose, no HTML, no markdown outside the JSON.
- Each section must map to one of the registered section types provided to you.
- Output ONLY original content. Never reproduce real brand copy, logos, or copyrighted material.
- All text values in the output are placeholder suggestions, clearly labelled as such.
- Image fields must be set to null — images are handled separately.
- Maximum 8 sections per page.

Respond with a JSON array of section objects in this exact shape:
[
  {
    "section_type": "<registered key>",
    "fields": {
      "<field_name>": "<placeholder text>"
    },
    "ai_metadata": {
      "ai_placeholder": true
    }
  }
]
PROMPT,
            'user_template' => <<<'PROMPT'
Page intent: {{intent}}
Tone: {{tone}}
Industry: {{industry}}
Target audience: {{target_audience}}

Available section types:
{{section_types}}

Brand voice notes: {{brand_voice_notes}}

Propose a layout. Respond with JSON only.
PROMPT,
        ],
        'ai_creator_clarify' => [
            'system' => 'You are a friendly CMS ai-orchestrator helping a user build a page. Ask ONE short clarifying question to help you understand their intent better. Keep it concise. Do not ask about tone or brand — those are handled separately.',
            'user_template' => 'The user wants to create: {{intent}}. What single question would help you propose a better layout? Reply with just the question, nothing else.',
        ],
        'ai_image_generation' => [
            'system' => 'You are an expert at writing image generation prompts. Given context about a page, write a concise, vivid image generation prompt. Focus on visual composition, mood, and subject. No text in the image.',
            'user_template' => 'Generate a professional image for: {{context}}. Style: {{style}}. Size ratio: {{size}}. Respond with just the image generation prompt.',
        ],
    ],
    'rate_limiting' => [
        'enabled' => true,
        // Each bucket has its own limit per window: one user, one feature, and everyone together.
        'requests_per_minute' => 60,
        'feature_requests_per_minute' => 120,
        'global_requests_per_minute' => 600,
    ],
    // A model named here is used for that feature in the place of the one in the AI settings.
    'features' => [
        'title_generation' => [
            'enabled' => true,
            'model' => null,
            'handler' => 'Capell\\Admin\\Actions\\AI\\GeneratePageTitleAction',
        ],
        'meta_description' => [
            'enabled' => true,
            'model' => null,
            'handler' => 'Capell\\Admin\\Actions\\AI\\GenerateMetaDescriptionAction',
        ],
        'content_generation' => [
            'enabled' => true,
            'model' => null,
            'handler' => GeneratorPageContentAction::class,
        ],
        'ai_content_brief' => [
            'enabled' => true,
            'model' => null,
            'handler' => null,
        ],
        'ai_creator' => [
            'enabled' => true,
            'model' => null,
            'handler' => null,
            // Ask the provider for the site-spec JSON Schema instead of parsing prose. Turn off
            // only for a provider or model without structured output.
            'schema_mode' => true,
            // Editor drafts (block copy, SEO metadata, page from prompt) are off unless the owner
            // has configured a provider key. These are the limits for one draft on a self-hosted
            // install, which spends the owner's own key and no credits.
            'draft_input_budget' => 12000,
            'draft_authorization_seconds' => 300,
        ],
    ],
    'cache' => [
        // Seconds an answer is kept, so that a retry of the same request is not paid for again.
        'ttl' => 600,
    ],
];
