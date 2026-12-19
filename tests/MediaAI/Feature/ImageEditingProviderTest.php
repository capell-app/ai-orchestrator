<?php

declare(strict_types=1);

use Capell\AIOrchestrator\Actions\RunAIOrchestratorCapabilityAction;
use Capell\AIOrchestrator\Data\AIOrchestratorRunData;
use Capell\AIOrchestrator\Providers\AIOrchestratorServiceProvider;
use Capell\AIOrchestrator\Support\AIOrchestratorModuleRegistry;
use Capell\Core\Contracts\Security\ResolvesHostAddresses;
use Capell\Core\Facades\CapellCore;
use Capell\Core\Models\Language;
use Capell\Core\Models\Media as CapellMedia;
use Capell\Core\Models\Page;
use Capell\Core\Models\Translation;
use Capell\MediaAI\Actions\CaptureImageDoctorExecutionContextAction;
use Capell\MediaAI\Actions\QueueBatchImageDoctorRequestsAction;
use Capell\MediaAI\Actions\RecordImageDoctorMetadataChangeAction;
use Capell\MediaAI\Actions\RestoreImageDoctorMetadataAction;
use Capell\MediaAI\Contracts\ImageDoctor;
use Capell\MediaAI\Contracts\ImageEditingProvider;
use Capell\MediaAI\Jobs\RunImageDoctorJob;
use Capell\MediaAI\Support\AIOrchestratorImageDoctor;
use Capell\MediaAI\Support\NullImageDoctor;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Http\Client\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Spatie\Activitylog\Models\Activity;

// Provider hosts are fictional, so answer DNS for them; the guarded client still checks
// that each answer is public and pins the connection to it.
beforeEach(function (): void {
    app()->instance(ResolvesHostAddresses::class, new class implements ResolvesHostAddresses
    {
        public function resolve(string $host): array
        {
            return ['93.184.216.34'];
        }
    });
});

beforeEach(function (): void {
    Storage::fake('public');
    config()->set('capell.media.model', CapellMedia::class);
    config()->set('media-library.media_model', CapellMedia::class);
    Language::factory()->english()->create();
});

function imageEditingActor(bool $global = true): Authenticatable&Model
{
    $actor = $global
        ? new class extends Authenticatable
        {
            /** @use HasFactory<Factory<static>> */
            use HasFactory;

            protected $table = 'users';

            public function isGlobalAdmin(): bool
            {
                return true;
            }

            public function hasRole(string $role): bool
            {
                return true;
            }

            /** @return Collection<int, int> */
            public function getAssignedSiteIds(): Collection
            {
                return collect();
            }
        }
    : new class extends Authenticatable
    {
        /** @use HasFactory<Factory<static>> */
        use HasFactory;

        protected $table = 'users';

        public function isGlobalAdmin(): bool
        {
            return false;
        }

        public function hasRole(string $role): bool
        {
            return false;
        }

        public function checkPermissionTo(string $permission): bool
        {
            return false;
        }

        /** @return Collection<int, int> */
        public function getAssignedSiteIds(): Collection
        {
            return collect();
        }
    };

    $actor->forceFill([
        'name' => 'Image Editing Actor',
        'email' => fake()->unique()->safeEmail(),
        'password' => bcrypt('password'),
    ])->save();

    Relation::morphMap([($global ? 'test-image-editing-admin' : 'test-image-editing-reader') => $actor::class], merge: true);

    return $actor;
}

function imageEditingMedia(?string $alt = null, ?string $caption = null, ?Page $page = null): CapellMedia
{
    /** @var CapellMedia $media */
    $media = ($page ?? Page::factory()->create())
        ->addMedia(UploadedFile::fake()->image('original-holiday-photo.jpg', 16, 16))
        // The page's image collection keeps a single file, so shared pages use the default collection.
        ->toMediaCollection($page instanceof Page ? 'default' : 'image');

    if ($alt !== null || $caption !== null) {
        $media->translations()->create([
            'language_id' => Language::query()->where('code', 'en')->value('id'),
            'meta' => array_filter(['alt' => $alt, 'caption' => $caption], is_string(...)),
        ]);
    }

    return $media;
}

/** @return array<string, mixed> */
function imageEditingMeta(CapellMedia $media): array
{
    $translation = Translation::query()
        ->where('translatable_type', $media->getMorphClass())
        ->where('translatable_id', $media->getKey())
        ->first();

    return $translation instanceof Translation && is_array($translation->meta) ? $translation->meta : [];
}

function imageEditingLatestEntryId(CapellMedia $media): string
{
    $entryId = RecordImageDoctorMetadataChangeAction::history($media)[0]['id'] ?? null;
    throw_unless(is_string($entryId), RuntimeException::class, 'Expected a metadata history entry.');

    return $entryId;
}

function mediaAIImageEditingKey(Model $model): int|string
{
    $key = $model->getKey();
    throw_unless(is_int($key) || is_string($key), RuntimeException::class, 'Expected a stable model key.');

    return $key;
}

function configureImageEditingProvider(string $endpoint = 'https://images.example.test/v1/edit', string $allowedHosts = 'images.example.test'): ImageDoctor
{
    config()->set('capell-media-ai.image_doctor.driver', 'ai_orchestrator');
    config()->set('capell-media-ai.image_doctor.provider', [
        'driver' => 'http',
        'endpoint' => $endpoint,
        'api_key' => 'test-provider-key',
        'allowed_hosts' => $allowedHosts,
        'connect_timeout_seconds' => 3,
        'timeout_seconds' => 30,
        'max_request_bytes' => 5_000_000,
        'max_response_bytes' => 5_000_000,
    ]);
    CapellCore::registerPackage('capell-app/ai-orchestrator', path: realpath(__DIR__ . '/../../../ai-orchestrator') ?: null);
    CapellCore::forcePackageInstalled('capell-app/ai-orchestrator');
    app()->instance(AIOrchestratorModuleRegistry::class, new AIOrchestratorModuleRegistry);
    app()->forgetInstance(ImageDoctor::class);
    app()->forgetInstance(ImageEditingProvider::class);
    app()->register(AIOrchestratorServiceProvider::class, force: true);

    return resolve(ImageDoctor::class);
}

function imageEditingJob(CapellMedia $media, Authenticatable&Model $actor, bool $overwriteMetadata = false): RunImageDoctorJob
{
    $key = $actor->getKey();
    throw_unless(is_int($key) || is_string($key), RuntimeException::class, 'Expected a stable actor key.');

    return new RunImageDoctorJob(
        CaptureImageDoctorExecutionContextAction::run($media, $actor),
        'improve',
        'Write accessible alt text and a caption.',
        'en',
        null,
        $actor::class,
        $key,
        $overwriteMetadata,
    );
}

it('registers the doctor-image capability itself when the first-party HTTP provider is configured', function (): void {
    expect(configureImageEditingProvider())->toBeInstanceOf(AIOrchestratorImageDoctor::class)
        ->and(resolve(AIOrchestratorModuleRegistry::class)->capability('media-ai', 'doctor-image')->key)->toBe('doctor-image');
});

it('keeps the image doctor unavailable when the provider endpoint is not https or not on the allow-list', function (string $endpoint, string $allowedHosts): void {
    expect(configureImageEditingProvider($endpoint, $allowedHosts))->toBeInstanceOf(NullImageDoctor::class);
})->with([
    'plain http' => ['http://images.example.test/v1/edit', 'images.example.test'],
    'host not allowed' => ['https://169.254.169.254/latest', 'images.example.test'],
    'credentials in url' => ['https://user:pass@images.example.test/v1/edit', 'images.example.test'],
    'empty allow-list' => ['https://images.example.test/v1/edit', ''],
]);

it('edits an image end to end through the queued job and sends the provider only the bounded request', function (): void {
    configureImageEditingProvider();
    Http::preventStrayRequests();
    Http::fake(['https://images.example.test/v1/edit' => Http::response([
        'alt_text' => 'A red bicycle leaning on a wall.',
        'caption' => 'Bicycle at the harbour.',
    ])]);
    $actor = imageEditingActor();
    $media = imageEditingMedia();

    imageEditingJob($media, $actor)->handle();

    Http::assertSent(function (Request $request) use ($media): bool {
        $body = $request->body();

        return $request->hasHeader('Authorization', 'Bearer test-provider-key')
            && $request['operation'] === 'improve'
            && $request['locale'] === 'en'
            && data_get($request->data(), 'image.mime_type') === 'image/jpeg'
            && is_string(data_get($request->data(), 'image.base64'))
            && ! str_contains($body, 'original-holiday-photo')
            && ! str_contains($body, (string) $media->uuid)
            && ! array_key_exists('media', $request->data());
    });
    expect(imageEditingMeta($media))->toMatchArray([
        'alt' => 'A red bicycle leaning on a wall.',
        'caption' => 'Bicycle at the harbour.',
    ]);
});

it('never follows a provider redirect and does not call the provider again', function (): void {
    configureImageEditingProvider();
    Http::fake(['https://images.example.test/v1/edit' => Http::response('', 302, ['Location' => 'https://elsewhere.example.test/'])]);
    $media = imageEditingMedia();

    imageEditingJob($media, imageEditingActor())->handle();

    Http::assertSentCount(1);
    expect(imageEditingMeta($media))->toBe([]);
});

it('sends the same idempotency key when a job is retried after the request never left', function (): void {
    configureImageEditingProvider();
    Http::fake(['https://images.example.test/v1/edit' => Http::sequence()
        ->pushFailedConnection()
        ->push(['alt_text' => 'A red bicycle leaning on a wall.'])]);
    $media = imageEditingMedia();
    $job = imageEditingJob($media, imageEditingActor());
    $retry = unserialize(serialize($job));
    throw_unless($retry instanceof RunImageDoctorJob, RuntimeException::class, 'Expected a restored job.');

    expect(fn () => $job->handle())->toThrow(RuntimeException::class);
    $retry->handle();

    $keys = Http::recorded()->map(fn (array $pair): string => $pair[0]->header('Idempotency-Key')[0] ?? '')->all();
    expect($keys)->toHaveCount(2)
        ->and($keys[0])->toBe($job->executionId)
        ->and($keys[1])->toBe($keys[0])
        ->and(imageEditingMeta($media)['alt'] ?? null)->toBe('A red bicycle leaning on a wall.');
});

it('does not call a paid provider again once the request was sent', function (Closure $response): void {
    configureImageEditingProvider();
    Http::fake(['https://images.example.test/v1/edit' => $response]);
    $media = imageEditingMedia();

    imageEditingJob($media, imageEditingActor())->handle();

    Http::assertSentCount(1);
    expect(imageEditingMeta($media))->toBe([]);
})->with([
    'server error' => [fn (): Closure => fn () => Http::response(['error' => 'busy'], 503)],
    'client error' => [fn (): Closure => fn () => Http::response(['error' => 'bad'], 422)],
    'not a json object' => [fn (): Closure => fn () => Http::response('not json', 200, ['Content-Type' => 'text/plain'])],
    'read timeout after send' => [fn () => Http::failedConnection('cURL error 28: Operation timed out after 30001 milliseconds with 0 bytes received')],
]);

it('says the batch allowance is switched off when the daily quota is zero', function (): void {
    configureImageEditingProvider();
    Queue::fake();
    config()->set('capell-media-ai.image_doctor.batch.daily_quota_per_actor', 0);
    imageEditingMedia();

    expect(fn (): int => QueueBatchImageDoctorRequestsAction::run(instructions: 'Describe the image.', actor: imageEditingActor()))
        ->toThrow(RuntimeException::class, (string) __('capell-ai-orchestrator::media-ai.batch_quota_disabled'));
    Queue::assertNotPushed(RunImageDoctorJob::class);
});

it('caps paid batch requests per site across every actor', function (): void {
    configureImageEditingProvider();
    Queue::fake();
    config()->set('capell-media-ai.image_doctor.batch.daily_quota_per_site', 2);
    $page = Page::factory()->create();
    imageEditingMedia(page: $page);
    imageEditingMedia(page: $page);
    imageEditingMedia(page: $page);

    expect(QueueBatchImageDoctorRequestsAction::run(instructions: 'Describe the image.', missingAltOnly: false, actor: imageEditingActor()))->toBe(2)
        ->and(QueueBatchImageDoctorRequestsAction::run(instructions: 'Write a caption.', missingAltOnly: false, actor: imageEditingActor()))->toBe(0);
    Queue::assertPushed(RunImageDoctorJob::class, 2);
});

it('denies a user-initiated orchestrator run of the capability for media the user cannot update', function (): void {
    configureImageEditingProvider();
    Http::fake();
    $media = imageEditingMedia();

    expect(fn (): mixed => RunAIOrchestratorCapabilityAction::run(new AIOrchestratorRunData(
        moduleKey: 'media-ai',
        capabilityKey: 'doctor-image',
        prompt: 'Improve it.',
        context: ['operation' => 'improve', 'instructions' => 'Improve it.', 'media' => ['id' => $media->getKey()]],
        actor: imageEditingActor(global: false),
    )))->toThrow(AuthorizationException::class);
    Http::assertNothingSent();
});

it('refuses a batch with a translated message and queues nothing when no provider is configured', function (): void {
    Queue::fake();
    imageEditingMedia();
    $actor = imageEditingActor();

    expect(fn (): int => QueueBatchImageDoctorRequestsAction::run(instructions: 'Describe the image.', actor: $actor))
        ->toThrow(RuntimeException::class, (string) __('capell-ai-orchestrator::media-ai.batch_provider_unavailable'));
    Queue::assertNotPushed(RunImageDoctorJob::class);

    $this->artisan('media-ai:doctor-batch', ['--actor' => (string) mediaAIImageEditingKey($actor)])
        ->expectsOutputToContain((string) __('capell-ai-orchestrator::media-ai.batch_provider_unavailable'))
        ->assertFailed();
});

it('keeps existing alt text and only fills empty metadata unless overwrite is chosen', function (): void {
    configureImageEditingProvider();
    Queue::fake();
    $actor = imageEditingActor();
    $media = imageEditingMedia(alt: 'Written by an editor.');

    expect(QueueBatchImageDoctorRequestsAction::run(instructions: 'Describe the image.', missingAltOnly: false, actor: $actor))->toBe(1);
    Queue::assertPushed(RunImageDoctorJob::class, fn (RunImageDoctorJob $job): bool => $job->overwriteMetadata === false);

    Http::fake(['https://images.example.test/v1/edit' => Http::response(['alt_text' => 'Generated alt.', 'caption' => 'Generated caption.'])]);
    imageEditingJob($media, $actor)->handle();

    expect(imageEditingMeta($media))->toMatchArray([
        'alt' => 'Written by an editor.',
        'caption' => 'Generated caption.',
    ]);
});

it('records an audited, restorable history entry when overwrite is explicitly chosen', function (): void {
    configureImageEditingProvider();
    Queue::fake();
    $actor = imageEditingActor();
    $media = imageEditingMedia(alt: 'Written by an editor.', caption: 'Editor caption.');

    QueueBatchImageDoctorRequestsAction::run(instructions: 'Describe the image.', missingAltOnly: false, actor: $actor, overwriteMetadata: true);
    Queue::assertPushed(RunImageDoctorJob::class, fn (RunImageDoctorJob $job): bool => $job->overwriteMetadata);

    Http::fake(['https://images.example.test/v1/edit' => Http::response(['alt_text' => 'Generated alt.', 'caption' => 'Generated caption.'])]);
    imageEditingJob($media, $actor, overwriteMetadata: true)->handle();

    expect(imageEditingMeta($media))->toMatchArray(['alt' => 'Generated alt.', 'caption' => 'Generated caption.']);

    $history = RecordImageDoctorMetadataChangeAction::history($media->refresh());
    expect($history)->toHaveCount(1)
        ->and($history[0]['previous'] ?? null)->toBe(['alt' => 'Written by an editor.', 'caption' => 'Editor caption.']);

    $audit = Activity::query()->where('log_name', 'media-ai')->where('event', 'metadata_overwritten')->latest('id')->first();
    expect($audit)->not->toBeNull()
        ->and($audit?->causer_id)->toBe($actor->getKey())
        ->and($audit?->subject_id)->toBe($media->getKey());

    RestoreImageDoctorMetadataAction::run($media->refresh(), imageEditingLatestEntryId($media), $actor);

    expect(imageEditingMeta($media))->toMatchArray(['alt' => 'Written by an editor.', 'caption' => 'Editor caption.'])
        ->and(Activity::query()->where('log_name', 'media-ai')->where('event', 'metadata_restored')->exists())->toBeTrue();
});

it('refuses to restore metadata that was edited after the overwrite', function (): void {
    configureImageEditingProvider();
    $actor = imageEditingActor();
    $media = imageEditingMedia(alt: 'Written by an editor.');
    Http::fake(['https://images.example.test/v1/edit' => Http::response(['alt_text' => 'Generated alt.'])]);
    imageEditingJob($media, $actor, overwriteMetadata: true)->handle();

    $translation = Translation::query()->where('translatable_id', $media->getKey())->where('translatable_type', $media->getMorphClass())->firstOrFail();
    $translation->forceFill(['meta' => ['alt' => 'Edited again by hand.']])->save();
    $entryId = imageEditingLatestEntryId($media->refresh());

    expect(fn () => RestoreImageDoctorMetadataAction::run($media, $entryId, $actor))
        ->toThrow(RuntimeException::class, (string) __('capell-ai-orchestrator::media-ai.restore_conflict'));
    expect(imageEditingMeta($media)['alt'])->toBe('Edited again by hand.');
});

it('refuses to restore metadata for an actor who cannot update the media', function (): void {
    configureImageEditingProvider();
    $media = imageEditingMedia(alt: 'Written by an editor.');
    Http::fake(['https://images.example.test/v1/edit' => Http::response(['alt_text' => 'Generated alt.'])]);
    imageEditingJob($media, imageEditingActor(), overwriteMetadata: true)->handle();
    $entryId = imageEditingLatestEntryId($media->refresh());

    expect(fn () => RestoreImageDoctorMetadataAction::run($media, $entryId, imageEditingActor(global: false)))
        ->toThrow(AuthorizationException::class);
    expect(imageEditingMeta($media)['alt'])->toBe('Generated alt.');
});

it('does not pick up images that Image Doctor generated when queuing a missing-alt batch', function (): void {
    configureImageEditingProvider();
    Queue::fake();
    $page = Page::factory()->create();
    $source = imageEditingMedia(page: $page);
    $generated = imageEditingMedia(page: $page);
    $generated->setCustomProperty('capell_media_ai', ['source_media_id' => $source->getKey(), 'operation' => 'improve'])->save();

    expect(QueueBatchImageDoctorRequestsAction::run(instructions: 'Describe the image.', actor: imageEditingActor()))->toBe(1);
    Queue::assertPushed(RunImageDoctorJob::class, 1);
});

it('records a provider host that resolves to an internal address as never sent and does not retry it', function (): void {
    configureImageEditingProvider();
    app()->instance(ResolvesHostAddresses::class, new class implements ResolvesHostAddresses
    {
        public function resolve(string $host): array
        {
            return ['10.0.0.5'];
        }
    });
    Http::fake();
    $log = Log::spy();
    $media = imageEditingMedia();

    imageEditingJob($media, imageEditingActor())->handle();

    Http::assertNothingSent();
    expect(imageEditingMeta($media))->toBe([]);
    $log->shouldHaveReceived('warning')
        ->withArgs(static fn (string $message, array $context): bool => str_contains($message, 'image editing provider request failed')
            && ($context['request_sent'] ?? null) === false)
        ->once();
});
