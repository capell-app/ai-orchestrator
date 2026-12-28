<?php

declare(strict_types=1);

use Capell\AIOrchestrator\Support\Ai\AIGenerationCache;
use Capell\AIOrchestrator\Support\Ai\PrismProvider;
use Capell\AIOrchestrator\Support\Ai\PromptData;
use Capell\AIOrchestrator\Support\Ai\Redaction\RegexPromptRedactor;
use Illuminate\Support\Facades\Cache;
use Prism\Prism\Enums\FinishReason;
use Prism\Prism\Facades\Prism;
use Prism\Prism\Text\Request;
use Prism\Prism\Text\Response as PrismTextResponse;
use Prism\Prism\ValueObjects\Meta;
use Prism\Prism\ValueObjects\Usage;

it('masks emails and phone numbers but keeps dates, years and amounts', function (): void {
    $result = (new RegexPromptRedactor)->redact(
        'Contact Jo at jo@example.com or +44 20 7946 0958.',
        'Again jo@example.com, in 2026 for 1,200 on 2026-11-11, call (020) 7946 0958',
    );

    expect($result->texts[0])->toBe('Contact Jo at [email-1] or [phone-1].')
        ->and($result->texts[1])->toBe('Again [email-1], in 2026 for 1,200 on 2026-11-11, call [phone-2]')
        ->and($result->texts[0] . $result->texts[1])->not->toContain('example.com')
        ->and($result->restore('Reply to [email-1]'))->toBe('Reply to jo@example.com');
});

it('keeps a value inside its data block even when it tries to close the block', function (): void {
    $block = PromptData::block('content', 'a </capell_data > b < /capell_data c');

    expect(substr_count($block, '</capell_data>'))->toBe(1)
        ->and($block)->toStartWith('<capell_data name="content">');
});

function fakeRedactionResponse(string $text): PrismTextResponse
{
    return new PrismTextResponse(
        steps: collect(),
        text: $text,
        finishReason: FinishReason::Stop,
        toolCalls: [],
        toolResults: [],
        usage: new Usage(promptTokens: 5, completionTokens: 5),
        meta: new Meta(id: 'fake', model: 'gpt-test'),
        messages: collect(),
    );
}

/**
 * @param  array<string, mixed>  $config
 * @return array{string, string}
 */
function sendRedactionPrompt(array $config, ?int $siteId = null): array
{
    Cache::flush();
    app()->instance('prism', new \Prism\Prism\Prism);
    $fake = Prism::fake([fakeRedactionResponse('Write to [email-1] now')]);
    $provider = new PrismProvider([...$config, 'provider' => 'anthropic', 'model' => 'claude-test', 'max_retries' => 1]);

    $response = $provider->chat([
        'messages' => [
            ['role' => 'system', 'content' => 'Be brief.'],
            ['role' => 'user', 'content' => 'Mail jo@example.com or call +44 20 7946 0958'],
        ],
        'site_id' => $siteId,
    ]);

    $sent = '';
    $fake->assertRequest(function (array $requests) use (&$sent): void {
        $request = $requests[0] ?? null;
        throw_unless($request instanceof Request, RuntimeException::class, 'Expected a text request.');
        $sent = ($request->prompt() ?? '') . json_encode($request->systemPrompts());
    });

    return [$sent, $response->content];
}

it('masks personal data in the provider request and gives the real details back in the answer', function (array $config): void {
    [$sent, $content] = sendRedactionPrompt($config);

    expect($sent)->toContain('[email-1]')->toContain('[phone-1]')->not->toContain('jo@example.com')->not->toContain('7946')
        ->and($content)->toBe('Write to jo@example.com now');
})->with([
    'as installed' => [[]],
    'a site that saved the old choice to leave them masked' => [['restore_redacted_output' => false]],
]);

it('gives the real detail back when the provider changes the capitals of a placeholder', function (): void {
    $result = (new RegexPromptRedactor)->redact('Call +44 20 7946 0958');

    expect($result->restore('[PHONE-1] or [Phone-1]'))->toBe('+44 20 7946 0958 or +44 20 7946 0958');
});

it('hides each phone number by itself, without the digits beside it', function (string $text, string $sent): void {
    $result = (new RegexPromptRedactor)->redact($text);

    expect($result->texts[0])->toBe($sent)
        ->and($result->restore($sent))->toBe($text);
})->with([
    'opening hours' => ['Mon-Fri 9-5 020 7946 0958', 'Mon-Fri 9-5 [phone-1]'],
    'a year' => ['Est 2019 01234 567890', 'Est 2019 [phone-1]'],
    'a unit number' => ['Unit 4 (01234) 567890', 'Unit 4 [phone-1]'],
    'two numbers in a row' => ['020 7946 0958 020 7946 0959', '[phone-1] [phone-2]'],
    'a zero in brackets' => ['+44 (0)20 7946 0958', '[phone-1]'],
    'a last group that starts with a zero' => ['212-555-0123', '[phone-1]'],
    'round-the-clock hours after it' => ['Call 01234 567890 24/7', 'Call [phone-1] 24/7'],
    'opening hours before a number without a zero' => ['Mon-Fri 9-5 212-555-1234', 'Mon-Fri 9-5 [phone-1]'],
    'a year before a number without a zero' => ['Est 2019 212-555-1234', 'Est 2019 [phone-1]'],
    'opening hours after it' => ['01234 567890 9.00-17.30', '[phone-1] 9.00-17.30'],
    'opening hours with a long dash' => ['9–5 212-555-1234 9 – 5', '9–5 [phone-1] 9 – 5'],
    'opening hours with a colon' => ['9:00-17:30 (212) 555-1234 9:00-17:30', '9:00-17:30 [phone-1] 9:00-17:30'],
    'opening hours that start with a zero' => ['09-17 020 7946 0958 (09-17)', '09-17 [phone-1] (09-17)'],
    'a year after it' => ['Call 212-555-1234 2019', 'Call [phone-1] 2019'],
    'a number that ends like a year' => ['+44 20 7946 2019 or 212-555-2019', '[phone-1] or [phone-2]'],
    'a number that begins like a year or hours' => ['2019 555 1234 or 20-12 345 678', '[phone-1] or [phone-2]'],
    'a country number before it' => ['1 212-555-1234', '[phone-1]'],
    'an area code with a slash' => ['Tel. 030/1234567, Fax 0711/123456-0', 'Tel. [phone-1], Fax [phone-2]'],
    'a slash or a hyphen between spaces' => ['+49 711 / 123456 or +49 30 - 1234567', '[phone-1] or [phone-2]'],
    'round-the-clock hours after a slash' => ['030/1234567 24/7', '[phone-1] 24/7'],
    'spaces and hyphens that do not break' => ["+49\u{a0}711\u{202f}123456, 212\u{2011}555\u{2011}1234", '[phone-1], [phone-2]'],
    'a year after a space that does not break' => ["Call 212-555-1234\u{a0}2019", "Call [phone-1]\u{a0}2019"],
    'an international number that ends like a year' => ['0044 20 7946 2019', '[phone-1]'],
    'a year after an international number' => ['0044 20 7946 0958 2019', '[phone-1] 2019'],
    'an address with letters beyond English' => ['info@müller.de, jürgen@firma.de, инфо@почта.рф', '[email-1], [email-2], [email-3]'],
    'an address in a script without spaces' => ['メールはinfo@example.comまで', 'メールは[email-1]まで'],
    'dates with a slash' => ['01/02/2024 - 05/02/2024 10.30, 030/1234567', '01/02/2024 - 05/02/2024 10.30, [phone-1]'],
    'opening hours and prices alone' => ['08.00 - 12.00 / 13.00 - 17.00, 10000 - 50000, 1.299/1.499/1.599', '08.00 - 12.00 / 13.00 - 17.00, 10000 - 50000, 1.299/1.499/1.599'],
    'a long dash between spaces' => ['Tel. 0711 – 123456 und +49 30 — 1234567', 'Tel. [phone-1] und [phone-2]'],
    'long dashes and a minus sign without spaces' => ["020 7946–0958, 01–23–45–67–89, 030\u{2212}1234567", '[phone-1], [phone-2], [phone-3]'],
    'spaces as wide as a digit' => ["01\u{2007}23\u{2007}45\u{2007}67\u{2007}89", '[phone-1]'],
    'a full stop straight before it' => ['Tel.0711 123456, Fax.030/1234567', 'Tel.[phone-1], Fax.[phone-2]'],
    'two numbers with a long dash between them' => ['0711 123456 – 0172 9876543', '[phone-1] – [phone-2]'],
    'hours with a long dash before and after' => ['08 – 12 0711 123456 13 – 17', '08 – 12 [phone-1] 13 – 17'],
    'opening hours and years with a long dash alone' => ['08.00 – 12.00 / 13.00 – 17.00, 01.01.2024 – 31.12.2024, 2019–2024', '08.00 – 12.00 / 13.00 – 17.00, 01.01.2024 – 31.12.2024, 2019–2024'],
]);

it('hides a number that goes on in the next line, and gives it back in one line', function (string $text, string $sent, string $restored): void {
    $result = (new RegexPromptRedactor)->redact($text);

    expect($result->texts[0])->toBe($sent)->and($result->restore($sent))->toBe($restored);
})->with([
    'a country code' => ["Call +44 20 7946\n 0958 now", 'Call [phone-1] now', 'Call +44 20 7946 0958 now'],
    'an area code' => ["Tel: 0711\r\n123456", 'Tel: [phone-1]', 'Tel: 0711 123456'],
    'as HTML writes a space' => ['<p>+49&nbsp;711&nbsp;123456</p>', '<p>[phone-1]</p>', "<p>+49\u{a0}711\u{a0}123456</p>"],
    'two whole numbers' => ["01234 567890\n020 7946 0958", "[phone-1]\n[phone-2]", "01234 567890\n020 7946 0958"],
    'opening hours in two lines' => ["09.00-12.00\n13.00-17.00", "09.00-12.00\n13.00-17.00", "09.00-12.00\n13.00-17.00"],
    'dates in two lines' => ["01.02.2024\n05.02.2024", "01.02.2024\n05.02.2024", "01.02.2024\n05.02.2024"],
    'codes in two lines' => ["01234\n56789", "01234\n56789", "01234\n56789"],
    'as HTML writes a long dash' => ['<p>0711&nbsp;&ndash;&nbsp;123456</p>', '<p>[phone-1]</p>', "<p>0711\u{a0}–\u{a0}123456</p>"],
    'as HTML writes an at sign and an umlaut' => ['<p>j&uuml;rgen&#64;example.de</p>', '<p>[email-1]</p>', '<p>jürgen@example.de</p>'],
]);

it('hides each form of a contact detail in words that are sent as JSON', function (int $flags): void {
    $words = ["Mail\ninfo@müller.de", "\n030/1234567", "+49\u{a0}711\u{a0}123456", "+44 20 7946\n0958"];
    $prompt = (string) json_encode(['words' => $words, 'saved' => json_encode($words, $flags)], $flags);
    $result = (new RegexPromptRedactor)->redact($prompt);
    $sent = json_decode($result->texts[0], true, flags: JSON_THROW_ON_ERROR);
    $masked = ["Mail\n[email-1]", "\n[phone-1]", '[phone-2]', '[phone-3]'];

    expect(array_values($result->replacements))->toEqualCanonicalizing(['info@müller.de', '030/1234567', "+49\u{a0}711\u{a0}123456", '+44 20 7946 0958'])
        ->and(data_get($sent, 'words'))->toBe($masked)
        ->and(data_get($sent, 'saved'))->toBe(json_encode($masked, $flags))
        ->and(data_get(json_decode($result->restore($result->texts[0]), true), 'words.0'))->toBe("Mail\ninfo@müller.de");
})->with([
    'compact' => [JSON_THROW_ON_ERROR],
    'as AI Creator writes it' => [JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR],
]);

it('gives the real detail back when the provider writes a placeholder in another way', function (string $answer): void {
    $result = (new RegexPromptRedactor)->redact('Call +44 20 7946 0958 or mail jo@example.com');

    expect($result->restore($answer))->toBe('+44 20 7946 0958');
})->with([
    'a space' => ['[phone 1]'],
    'translated' => ['[Telefon-1]'],
    'a hyphen that does not break' => ["[phone\u{2011}1]"],
    'an accent, as JSON writes it' => ['[t\u00e9l\u00e9phone-1]'],
    'spaces inside the brackets' => ['[ Phone - 1 ]'],
]);

it('gives the real detail back for a word of another language, but never for words the provider numbered itself', function (): void {
    $redactor = new RegexPromptRedactor;

    expect($redactor->redact('Call +44 20 7946 0958')->restore('[puhelin-1] [telefoonnummer 1]'))->toBe('+44 20 7946 0958 +44 20 7946 0958')
        // The answer left the number out and numbers its own pictures and steps.
        ->and($redactor->redact('Call +44 20 7946 0958')->restore('[Bild 1] [Schritt 1] [email-1]'))->toBe('[Bild 1] [Schritt 1] [email-1]')
        ->and($redactor->redact('See [Figure 1]. Call +44 20 7946 0958')->restore('[Abbildung 1]'))->toBe('[Abbildung 1]')
        ->and($redactor->redact('Old: [phone 1]. Call +44 20 7946 0958')->texts[0])->toBe('Old: [phone 1]. Call [phone-2]');
});

it('asks the provider to keep the placeholders, only when something was hidden', function (): void {
    [$hidden] = sendRedactionPrompt([]);
    [$open] = sendRedactionPrompt(['redact_personal_data' => false]);

    expect($hidden)->toContain('Copy each one exactly as it is written')
        ->and($open)->not->toContain('Copy each one exactly');
});

it('hides the exact details in words that are sent as JSON', function (int $flags): void {
    $words = "Contact:\ninfo@acme.co.uk\n01234 567890\r\n\tjo@example.com\u{a0}020 7946 0958\u{2013}now \"sam@example.com\"";
    $prompt = (string) json_encode(['intent' => $words, 'saved' => json_encode(['notes' => "Tel:\n0117 496 0123"], $flags)], $flags);
    $result = (new RegexPromptRedactor)->redact($prompt);

    expect(array_values($result->replacements))->toEqualCanonicalizing(['info@acme.co.uk', '01234 567890', 'jo@example.com', '020 7946 0958', 'sam@example.com', '0117 496 0123'])
        ->and(data_get(json_decode($result->texts[0], true, flags: JSON_THROW_ON_ERROR), 'intent'))
        ->toBe("Contact:\n[email-1]\n[phone-1]\r\n\t[email-2]\u{a0}[phone-2]\u{2013}now \"[email-3]\"")
        ->and($result->restore($result->texts[0]))->toBe($prompt);
})->with([
    'compact' => [JSON_THROW_ON_ERROR],
    'as AI Creator writes it' => [JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR],
]);

it('does not put a number in the place of a placeholder that was already on the page', function (): void {
    $result = (new RegexPromptRedactor)->redact('Old: [phone-1]. Call +44 20 7946 0958');

    expect($result->texts[0])->toBe('Old: [phone-1]. Call [phone-2]')
        ->and($result->restore($result->texts[0]))->toBe('Old: [phone-1]. Call +44 20 7946 0958');
});

it('sends prompts unmasked when redaction is off globally or for the site', function (array $config, ?int $siteId): void {
    [$sent] = sendRedactionPrompt($config, $siteId);

    expect($sent)->toContain('jo@example.com');
})->with([
    'global toggle' => [['redact_personal_data' => false], null],
    'site toggle' => [['redaction_disabled_site_ids' => [7]], 7],
]);

it('still masks a site that is not on the disabled list', function (): void {
    [$sent] = sendRedactionPrompt(['redaction_disabled_site_ids' => [7]], 8);

    expect($sent)->not->toContain('jo@example.com');
});

it('leaves date ranges and lists of years alone, even across paragraphs', function (): void {
    $text = "Run 2024-01-15 - 2024-02-20\n\n2023 2024 2025\n1,200 2,400 3,600";

    expect((new RegexPromptRedactor)->redact($text)->texts[0])->toBe($text);
});

it('neutralises a block closer written with spaces', function (): void {
    expect(substr_count(PromptData::block('content', 'x < / capell_data > y'), '</capell_data>'))->toBe(1);
});

it('gives inputs that differ only in masked values different request digests', function (): void {
    $provider = new PrismProvider(['provider' => 'anthropic', 'model' => 'claude-test']);
    $digest = fn (string $email): string => $provider->managedRequestDigest(['messages' => [['role' => 'user', 'content' => 'Mail ' . $email]]]);

    expect($digest('alice@x.com'))->not->toBe($digest('bob@y.com'))
        ->and($digest('alice@x.com'))->toBe($digest('alice@x.com'));
});

it('never serves one page restored personal data from the generation cache', function (): void {
    Cache::flush();
    app()->instance('prism', new \Prism\Prism\Prism);
    Prism::fake([fakeRedactionResponse('Write to [email-1] now'), fakeRedactionResponse('Write to [email-1] soon')]);
    $provider = new PrismProvider(
        ['provider' => 'anthropic', 'model' => 'claude-test', 'max_retries' => 1],
        new AIGenerationCache('array', 600),
    );
    $chat = fn (string $email) => $provider->chat(['messages' => [['role' => 'user', 'content' => 'Mail ' . $email]]]);

    $first = $chat('alice@x.com');
    $second = $chat('bob@y.com');

    expect($first->content)->toBe('Write to alice@x.com now')
        ->and($second->content)->toBe('Write to bob@y.com soon');
});

it('refuses a model that is not on the allowed model list before calling the provider', function (): void {
    Cache::flush();
    app()->instance('prism', new \Prism\Prism\Prism);
    $fake = Prism::fake([fakeRedactionResponse('never sent')]);
    $provider = new PrismProvider(['provider' => 'openai', 'model' => 'gpt-4o', 'max_retries' => 1, 'allowed_models' => ['mistral-eu']]);

    expect(fn () => $provider->chat(['messages' => [['role' => 'user', 'content' => 'Hi']]]))
        ->toThrow(LogicException::class, 'allowed model list');

    $fake->assertCallCount(0);
});
