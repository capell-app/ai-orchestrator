<?php

declare(strict_types=1);

use Capell\Admin\Enums\ResourceEnum;
use Capell\Admin\Support\AdminSurfaceLookup;
use Capell\AIOrchestrator\Models\AIGenerationHistory;
use Capell\AiSpendCaps\Settings\SpendCapSettings;
use Capell\Core\Enums\MediaCollectionEnum;
use Capell\Core\Models\Language;
use Capell\Core\Models\Media;
use Capell\Core\Models\Page;
use Capell\MediaAI\Actions\CaptureImageDoctorExecutionContextAction;
use Capell\MediaAI\Actions\ExecuteImageDoctorRequestAction;
use Capell\MediaAI\Actions\QueueImageDoctorRequestAction;
use Capell\MediaAI\Contracts\ImageDoctor;
use Capell\MediaAI\Data\ImageDoctorExecutionContext;
use Capell\MediaAI\Data\ImageDoctorExecutionResultData;
use Capell\MediaAI\Data\ImageDoctorRequest;
use Capell\MediaAI\Data\ImageDoctorResult;
use Capell\MediaAI\Enums\ImageDoctorExecutionOutcome;
use Capell\MediaAI\Jobs\RunImageDoctorJob;
use Capell\MediaAI\Support\ImageDoctorEditCollection;
use Capell\MediaAI\Tests\Fixtures\LatestTwoGalleryPage;
use Capell\MediaAI\Tests\Fixtures\RecordingImageDoctor;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Http\UploadedFile;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Notifications\Notifiable;
use Illuminate\Queue\TimeoutExceededException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;

beforeEach(function (): void {
    Storage::fake('public');
    config()->set('capell.media.model', Media::class);
    config()->set('media-library.media_model', Media::class);
});

function createImageDoctorExecutionActor(): Authenticatable&Model
{
    $actor = new class extends Authenticatable
    {
        /** @use HasFactory<Factory<static>> */
        use HasFactory;

        use Notifiable;

        protected $table = 'users';

        public function isGlobalAdmin(): bool
        {
            return (bool) config('testing.image_doctor_global_admin', true);
        }

        public function hasRole(string $role): bool
        {
            return (bool) config('testing.image_doctor_global_admin', true);
        }

        /** @return Collection<int, int> */
        public function getAssignedSiteIds(): Collection
        {
            return collect();
        }
    };

    Relation::morphMap(['media-ai-execution-actor' => $actor::class]);

    $actor->forceFill([
        'name' => 'Media AI Execution Admin',
        'email' => fake()->unique()->safeEmail(),
        'password' => bcrypt('password'),
    ])->save();

    return $actor;
}

/**
 * @return array{context: ImageDoctorExecutionContext, media: Media, actor: Authenticatable&Model}
 */
function createImageDoctorExecutionFixture(): array
{
    $actor = createImageDoctorExecutionActor();
    $media = Page::factory()
        ->create()
        ->addMedia(UploadedFile::fake()->image('execution.jpg', 120, 80))
        ->toMediaCollection('default', 'public');

    return [
        'context' => CaptureImageDoctorExecutionContextAction::run($media, $actor),
        'media' => $media,
        'actor' => $actor,
    ];
}

function imageDoctorExecutionRequest(string $operation = 'improve'): ImageDoctorRequest
{
    return new ImageDoctorRequest(
        operation: $operation,
        instructions: 'Prepare this image for the product catalogue.',
        locale: 'en',
        model: 'image-editor',
    );
}

function imageDoctorExecutionModelKey(Model $model): int|string
{
    $key = $model->getKey();

    if (! is_int($key) && ! is_string($key)) {
        throw new RuntimeException('Expected a stable image doctor test model key.');
    }

    return $key;
}

it('returns a typed queued result when dispatching an image doctor request', function (): void {
    Queue::fake();
    $fixture = createImageDoctorExecutionFixture();
    $request = imageDoctorExecutionRequest();

    $result = QueueImageDoctorRequestAction::run(
        $fixture['context'],
        $request,
        $fixture['actor']::class,
        imageDoctorExecutionModelKey($fixture['actor']),
    );

    expect($result->outcome)->toBe(ImageDoctorExecutionOutcome::Queued)
        ->and($result->applicationDigest)->toBe($request->applicationDigest($fixture['context']))
        ->and($result->message)->toBe(__('capell-ai-orchestrator::media-ai.queued'));

    Queue::assertPushed(
        RunImageDoctorJob::class,
        fn (RunImageDoctorJob $job): bool => $job->uniqueId() === $result->applicationDigest,
    );
});

it('returns a reviewable result and preserves the source when image output is created', function (): void {
    $fixture = createImageDoctorExecutionFixture();
    $request = imageDoctorExecutionRequest('remove_background');
    app()->instance(ImageDoctor::class, new RecordingImageDoctor(new ImageDoctorResult(
        successful: true,
        message: 'Background removed.',
        imageBase64: 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII=',
        imageMimeType: 'image/png',
        imageFileName: 'catalogue-output.png',
    )));

    $result = ExecuteImageDoctorRequestAction::run($fixture['context'], $request);
    $derivedMedia = Media::query()
        ->where('model_type', $fixture['media']->model_type)
        ->where('model_id', $fixture['media']->model_id)
        ->whereKeyNot($fixture['media']->getKey())
        ->sole();

    expect($result->outcome)->toBe(ImageDoctorExecutionOutcome::Reviewable)
        ->and($result->applicationDigest)->toBe($request->applicationDigest($fixture['context']))
        ->and($derivedMedia->file_name)->toBe('catalogue-output.png')
        ->and($derivedMedia->getCustomProperty('capell_media_ai.application_digest'))
        ->toBe($result->applicationDigest)
        ->and(Storage::disk('public')->exists($fixture['media']->getPathRelativeToRoot()))
        ->toBeTrue();
});

it('returns an applied result when localized metadata is written', function (): void {
    $language = Language::factory()->english()->create();
    $fixture = createImageDoctorExecutionFixture();
    $request = imageDoctorExecutionRequest();
    app()->instance(ImageDoctor::class, new RecordingImageDoctor(new ImageDoctorResult(
        successful: true,
        message: 'Metadata applied.',
        altText: 'A blue product bottle on a white background.',
        caption: 'Blue bottle prepared for the summer catalogue.',
    )));

    $result = ExecuteImageDoctorRequestAction::run($fixture['context'], $request);
    $translation = $fixture['media']->translations()
        ->where('language_id', $language->getKey())
        ->sole();

    expect($result->outcome)->toBe(ImageDoctorExecutionOutcome::Applied)
        ->and($translation->meta['alt'] ?? null)
        ->toBe('A blue product bottle on a white background.')
        ->and($translation->meta['caption'] ?? null)
        ->toBe('Blue bottle prepared for the summer catalogue.');
});

it('asks no image service for a person who has used up their daily limit, and says why', function (): void {
    $fixture = createImageDoctorExecutionFixture();
    $doctor = new RecordingImageDoctor;
    app()->instance(ImageDoctor::class, $doctor);
    $settings = new SpendCapSettings;
    $settings->per_user_daily_limit = 1.0;

    app()->instance(SpendCapSettings::class, $settings);
    AIGenerationHistory::query()->create([
        'action' => 'page_question',
        'model' => 'gpt-4o',
        'prompt_tokens' => 1_000_000,
        'completion_tokens' => 1_000_000,
        'total_tokens' => 2_000_000,
        'duration' => 0.1,
        'created_by_user_id' => $fixture['actor']->getKey(),
    ]);

    $result = ExecuteImageDoctorRequestAction::run($fixture['context'], imageDoctorExecutionRequest());

    expect($doctor->calls)->toBe(0)
        ->and($result->outcome)->toBe(ImageDoctorExecutionOutcome::Refused)
        ->and($result->message)->toBe(__('capell-ai-orchestrator::spend-caps.denied_daily_limit'));
});

it('returns a refused result when successful provider output is not safe to apply', function (): void {
    $fixture = createImageDoctorExecutionFixture();
    app()->instance(
        ImageDoctor::class,
        new RecordingImageDoctor(ImageDoctorResult::success('No applicable output.')),
    );

    $result = ExecuteImageDoctorRequestAction::run(
        $fixture['context'],
        imageDoctorExecutionRequest(),
    );

    expect($result->outcome)->toBe(ImageDoctorExecutionOutcome::Refused)
        ->and($result->outcome->shouldRetry())->toBeFalse()
        ->and($result->message)->toBe(__('capell-ai-orchestrator::media-ai.output_refused'));
});

it('returns a non-retryable refused result when the source image was deleted', function (): void {
    $fixture = createImageDoctorExecutionFixture();
    $request = imageDoctorExecutionRequest();
    $fixture['media']->delete();

    $result = ExecuteImageDoctorRequestAction::run(
        $fixture['context'],
        $request,
        $fixture['actor']::class,
        imageDoctorExecutionModelKey($fixture['actor']),
    );

    $notice = DatabaseNotification::query()->sole();

    expect($notice->getAttribute('notifiable_id'))->toEqual($fixture['actor']->getKey())
        ->and($notice->data['title'] ?? null)->toBe(__('capell-ai-orchestrator::media-ai.source_unavailable'))
        ->and($result->outcome)->toBe(ImageDoctorExecutionOutcome::Refused)
        ->and($result->outcome->shouldRetry())->toBeFalse()
        ->and($result->message)->toBe(__('capell-ai-orchestrator::media-ai.source_unavailable'));
});

it('returns a retryable failed result when the provider cannot complete the request', function (): void {
    $fixture = createImageDoctorExecutionFixture();
    app()->instance(
        ImageDoctor::class,
        new RecordingImageDoctor(ImageDoctorResult::failure('Provider unavailable.')),
    );

    $result = ExecuteImageDoctorRequestAction::run(
        $fixture['context'],
        imageDoctorExecutionRequest(),
    );

    expect($result->outcome)->toBe(ImageDoctorExecutionOutcome::Failed)
        ->and($result->outcome->shouldRetry())->toBeTrue()
        ->and($result->message)->toBe('Provider unavailable.')
        ->and(Media::query()
            ->where('model_type', $fixture['media']->model_type)
            ->where('model_id', $fixture['media']->model_id)
            ->count())
        ->toBe(1);
});

it('keeps generated image application idempotent across queue retries', function (): void {
    $fixture = createImageDoctorExecutionFixture();
    $request = imageDoctorExecutionRequest('remove_background');
    $doctor = new RecordingImageDoctor(new ImageDoctorResult(
        successful: true,
        imageBase64: 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII=',
        imageMimeType: 'image/png',
        imageFileName: 'retry-output.png',
    ));
    app()->instance(ImageDoctor::class, $doctor);

    $first = ExecuteImageDoctorRequestAction::run($fixture['context'], $request);
    $retry = ExecuteImageDoctorRequestAction::run($fixture['context'], $request);

    expect($first->outcome)->toBe(ImageDoctorExecutionOutcome::Reviewable)
        ->and($retry->outcome)->toBe(ImageDoctorExecutionOutcome::Reviewable)
        ->and(Media::query()
            ->where('model_type', $fixture['media']->model_type)
            ->where('model_id', $fixture['media']->model_id)
            ->whereKeyNot($fixture['media']->getKey())
            ->count())
        ->toBe(1);
});

it('delegates failed execution outcomes to the queue retry boundary', function (): void {
    $fixture = createImageDoctorExecutionFixture();
    $request = imageDoctorExecutionRequest();
    $doctor = new RecordingImageDoctor(ImageDoctorResult::failure('Provider unavailable.'));
    app()->instance(ImageDoctor::class, $doctor);
    $job = new RunImageDoctorJob(
        context: $fixture['context'],
        operation: $request->operation,
        instructions: $request->instructions,
        locale: $request->locale,
        model: $request->model,
        notifiableClass: null,
        notifiableKey: null,
    );

    expect(fn () => $job->handle())
        ->toThrow(RuntimeException::class, 'Provider unavailable.')
        ->and($doctor->calls)->toBe(1);
});

it('waits before retrying a transient provider failure and retries it only once', function (): void {
    $job = imageDoctorExecutionJob(createImageDoctorExecutionFixture());

    expect($job->tries)->toBe(2)
        ->and($job->backoff())->toBe([30]);
});

/** @param array{context: ImageDoctorExecutionContext, media: Media, actor: Authenticatable&Model} $fixture */
function imageDoctorExecutionJob(array $fixture): RunImageDoctorJob
{
    $request = imageDoctorExecutionRequest();

    return new RunImageDoctorJob(
        context: $fixture['context'],
        operation: $request->operation,
        instructions: $request->instructions,
        locale: $request->locale,
        model: $request->model,
        notifiableClass: $fixture['actor']::class,
        notifiableKey: imageDoctorExecutionModelKey($fixture['actor']),
    );
}

it('records one safe durable final failure after exhausted provider attempts or timeout', function (Throwable $failure): void {
    $fixture = createImageDoctorExecutionFixture();
    $original = $fixture['media']->refresh()->getAttributes();
    app()->instance(ImageDoctor::class, new RecordingImageDoctor(ImageDoctorResult::failure('secret-provider-token')));
    $job = imageDoctorExecutionJob($fixture);

    expect(fn () => $job->handle())->toThrow(RuntimeException::class);
    expect(DatabaseNotification::query()->count())->toBe(0);

    $job->failed($failure);
    $job->failed($failure);

    $notification = DatabaseNotification::query()->sole();
    expect($notification->getAttribute('notifiable_id'))->toEqual($fixture['actor']->getKey())
        ->and(data_get($notification->getAttribute('data'), 'status'))->toBe('danger')
        ->and(data_get($notification->getAttribute('data'), 'title'))->toBe(__('capell-ai-orchestrator::media-ai.final_failure'))
        ->and(data_get($notification->getAttribute('data'), 'body'))->toContain(__('capell-ai-orchestrator::media-ai.final_failure_next_step', ['image' => $fixture['media']->name]))
        ->and(json_encode($notification->getAttribute('data')))->not->toContain('secret-provider-token')->not->toContain('secret-timeout-token')
        ->and($fixture['media']->refresh()->getAttributes())->toBe($original)
        ->and($fixture['media']->translations()->count())->toBe(0)
        ->and(Media::query()->count())->toBe(1);
})->with([
    'provider failure' => fn (): Throwable => new RuntimeException('secret-provider-token'),
    'timeout' => fn (): Throwable => new TimeoutExceededException('secret-timeout-token'),
]);

it('does not announce a transient failure and does not overwrite a successful duplicate with failure', function (): void {
    Language::factory()->english()->create();
    $fixture = createImageDoctorExecutionFixture();
    $job = imageDoctorExecutionJob($fixture);
    app()->instance(ImageDoctor::class, new RecordingImageDoctor(ImageDoctorResult::failure('Transient outage')));
    expect(fn () => $job->handle())->toThrow(RuntimeException::class);
    expect(DatabaseNotification::query()->count())->toBe(0);

    app()->instance(ImageDoctor::class, new RecordingImageDoctor(new ImageDoctorResult(successful: true, altText: 'Reviewed image')));
    $job->handle();
    $job->handle();
    $job->failed(new RuntimeException('A delayed duplicate failed'));
    expect(DatabaseNotification::query()->count())->toBe(1)
        ->and(data_get(DatabaseNotification::query()->sole()->getAttribute('data'), 'status'))->toBe('success');
});

it('does not disclose a deleted or newly inaccessible source through final failure notices', function (string $state): void {
    $fixture = createImageDoctorExecutionFixture();
    $job = imageDoctorExecutionJob($fixture);
    if ($state === 'deleted') {
        $fixture['media']->delete();
    } else {
        config()->set('testing.image_doctor_global_admin', false);
        Gate::before(fn ($actor, string $ability): ?bool => $ability === 'update' ? false : null);
    }

    $job->failed(new RuntimeException('Provider failure'));

    expect(DatabaseNotification::query()->count())->toBe(0);
})->with(['deleted', 'revoked']);

it('never sends terminal failure to a recipient other than the initiating editor', function (): void {
    $fixture = createImageDoctorExecutionFixture();
    $other = createImageDoctorExecutionActor();
    $job = new RunImageDoctorJob(
        context: $fixture['context'],
        operation: 'improve',
        instructions: 'Repair',
        locale: 'en',
        model: null,
        notifiableClass: $other::class,
        notifiableKey: imageDoctorExecutionModelKey($other),
    );
    $job->failed(new RuntimeException('Provider failure'));

    expect(DatabaseNotification::query()->count())->toBe(0);
});

it('rolls back metadata if its durable success outcome cannot be recorded', function (): void {
    Language::factory()->english()->create();
    $fixture = createImageDoctorExecutionFixture();
    app()->instance(ImageDoctor::class, new RecordingImageDoctor(new ImageDoctorResult(successful: true, altText: 'Pending metadata')));
    DatabaseNotification::creating(static function (): never {
        throw new RuntimeException('Notification storage unavailable');
    });

    try {
        expect(fn () => imageDoctorExecutionJob($fixture)->handle())->toThrow(RuntimeException::class, 'Notification storage unavailable');
        expect($fixture['media']->translations()->count())->toBe(0)
            ->and(DatabaseNotification::query()->count())->toBe(0);
    } finally {
        DatabaseNotification::flushEventListeners();
    }
});

it('records a fresh retry outcome after an earlier dispatch finally failed', function (): void {
    Language::factory()->english()->create();
    $fixture = createImageDoctorExecutionFixture();
    imageDoctorExecutionJob($fixture)->failed(new RuntimeException('Earlier outage'));
    app()->instance(ImageDoctor::class, new RecordingImageDoctor(new ImageDoctorResult(successful: true, altText: 'Recovered image')));

    imageDoctorExecutionJob($fixture)->handle();

    expect(DatabaseNotification::query()->count())->toBe(2)
        ->and(DatabaseNotification::query()->get()->pluck('data.status')->all())->toContain('danger', 'success');
});

it('handles an older queued payload without a dispatch identifier', function (): void {
    $fixture = createImageDoctorExecutionFixture();
    $job = imageDoctorExecutionJob($fixture);
    unset($job->executionId);
    $restored = unserialize(serialize($job));
    $this->assertInstanceOf(RunImageDoctorJob::class, $restored);

    $restored->failed(new RuntimeException('Legacy job exhausted'));
    $restored->failed(new RuntimeException('Repeated legacy callback'));

    expect(DatabaseNotification::query()->count())->toBe(1);
});

it('keeps existing metadata for a queued payload from before the metadata policy was added', function (): void {
    $language = Language::factory()->english()->create();
    $fixture = createImageDoctorExecutionFixture();
    $translation = $fixture['media']->translations()->create([
        'language_id' => $language->getKey(),
        'meta' => ['alt' => 'Original alt'],
    ]);
    $payload = imageDoctorExecutionJob($fixture)->__serialize();
    unset($payload['overwriteMetadata']);
    $restored = new ReflectionClass(RunImageDoctorJob::class)->newInstanceWithoutConstructor();
    $restored->__unserialize($payload);

    app()->instance(ImageDoctor::class, new RecordingImageDoctor(new ImageDoctorResult(successful: true, altText: 'Generated alt')));

    $restored->handle();
    $restored->failed(new RuntimeException('Delayed failure'));

    expect(data_get($translation->refresh()->getAttribute('meta'), 'alt'))->toBe('Original alt');
});

it('replaces final failure when the same serialised payload recovers and rejects delayed failure', function (bool $legacy, bool $reviewable): void {
    Language::factory()->english()->create();
    $fixture = createImageDoctorExecutionFixture();
    $job = imageDoctorExecutionJob($fixture);
    if ($legacy) {
        unset($job->executionId);
    }

    $payload = serialize($job);
    app()->instance(ImageDoctor::class, new RecordingImageDoctor(ImageDoctorResult::failure('Outage')));
    expect(fn () => $job->handle())->toThrow(RuntimeException::class, 'Outage');
    $job->failed(new RuntimeException('Exhausted'));
    $notice = DatabaseNotification::query()->sole();
    expect(data_get($notice->getAttribute('data'), 'status'))->toBe('danger');
    $notice->markAsRead();

    $retry = unserialize($payload);
    $this->assertInstanceOf(RunImageDoctorJob::class, $retry);
    app()->instance(ImageDoctor::class, new RecordingImageDoctor(new ImageDoctorResult(
        successful: true,
        altText: 'Recovered image',
        imageBase64: $reviewable ? 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII=' : null,
        imageMimeType: $reviewable ? 'image/png' : null,
        imageFileName: $reviewable ? 'recovered.png' : null,
    )));
    $retry->handle();

    $notice = DatabaseNotification::query()->sole();
    expect(data_get($notice->getAttribute('data'), 'status'))->toBe('success')
        ->and($notice->getAttribute('read_at'))->toBeNull()
        ->and(data_get($fixture['media']->refresh()->translations()->sole()->getAttribute('meta'), 'alt'))->toBe('Recovered image')
        ->and(Media::query()->count())->toBe($reviewable ? 2 : 1);
    $notice->markAsRead();
    $retry->handle();
    $job->failed(new RuntimeException('Delayed failure'));
    $notice = DatabaseNotification::query()->sole();
    expect(data_get($notice->getAttribute('data'), 'status'))->toBe('success')
        ->and($notice->getAttribute('read_at'))->not->toBeNull();
})->with(['dispatch identifier' => false, 'legacy digest' => true])->with(['applied metadata' => false, 'reviewable image' => true]);

it('keeps the earlier failure and rolls back recovered output when outcome promotion cannot be stored', function (): void {
    Language::factory()->english()->create();
    $fixture = createImageDoctorExecutionFixture();
    $job = imageDoctorExecutionJob($fixture);
    $job->failed(new RuntimeException('Earlier outage'));

    $failure = DatabaseNotification::query()->sole()->getAttributes();
    DB::listen(static function (QueryExecuted $query): void {
        if (str_starts_with(strtolower($query->sql), 'update') && str_contains($query->sql, 'notifications')) {
            throw new RuntimeException('Notification storage unavailable');
        }
    });
    app()->instance(ImageDoctor::class, new RecordingImageDoctor(new ImageDoctorResult(successful: true, altText: 'Pending recovery')));

    expect(fn () => $job->handle())->toThrow(RuntimeException::class, 'Notification storage unavailable');
    expect($fixture['media']->translations()->count())->toBe(0)
        ->and(DatabaseNotification::query()->sole()->getAttributes())->toBe($failure);
});

it('persists an exact generated media navigation action rather than a generic success', function (): void {
    $fixture = createImageDoctorExecutionFixture();
    $request = imageDoctorExecutionRequest('remove_background');
    app()->instance(ImageDoctor::class, new RecordingImageDoctor(new ImageDoctorResult(
        successful: true,
        imageBase64: 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII=',
        imageMimeType: 'image/png',
        imageFileName: 'result.png',
    )));
    ExecuteImageDoctorRequestAction::run($fixture['context'], $request, $fixture['actor']::class, imageDoctorExecutionModelKey($fixture['actor']));
    $generated = Media::query()->whereKeyNot($fixture['media']->getKey())->sole();
    $notification = DatabaseNotification::query()->sole();
    $data = $notification->getAttribute('data');
    $resource = AdminSurfaceLookup::resource(ResourceEnum::Media);

    expect(data_get($data, 'actions.0.url'))->toBe($resource::getUrl('edit', ['record' => $generated]))
        ->and(data_get($data, 'body'))->toContain($fixture['media']->name, __('capell-ai-orchestrator::media-ai.operations.remove_background'));
});

it('links metadata completion to the original and lists only written fields', function (): void {
    Language::factory()->english()->create();
    $fixture = createImageDoctorExecutionFixture();
    app()->instance(ImageDoctor::class, new RecordingImageDoctor(new ImageDoctorResult(successful: true, altText: 'An accessible description')));
    $result = ExecuteImageDoctorRequestAction::run($fixture['context'], imageDoctorExecutionRequest(), $fixture['actor']::class, imageDoctorExecutionModelKey($fixture['actor']));
    $notification = DatabaseNotification::query()->sole();
    $data = $notification->getAttribute('data');
    $resource = AdminSurfaceLookup::resource(ResourceEnum::Media);
    expect($result->output?->resultMediaId)->toBe($fixture['context']->mediaId)
        ->and($result->output?->metadataFields)->toBe(['alt'])
        ->and(data_get($data, 'actions.0.url'))->toBe($resource::getUrl('edit', ['record' => $fixture['media']]))
        ->and(data_get($data, 'body'))->toContain(__('capell-ai-orchestrator::media-ai.field_alt'));
});

it('keeps simultaneous result references separate for different requests on the same source', function (): void {
    $fixture = createImageDoctorExecutionFixture();
    app()->instance(ImageDoctor::class, new RecordingImageDoctor(new ImageDoctorResult(
        successful: true,
        imageBase64: 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII=',
        imageMimeType: 'image/png',
        imageFileName: 'result.png',
    )));
    $first = ExecuteImageDoctorRequestAction::run($fixture['context'], imageDoctorExecutionRequest('remove_background'), $fixture['actor']::class, imageDoctorExecutionModelKey($fixture['actor']));
    $second = ExecuteImageDoctorRequestAction::run($fixture['context'], imageDoctorExecutionRequest('improve'), $fixture['actor']::class, imageDoctorExecutionModelKey($fixture['actor']));
    expect($first->output?->resultMediaId)->not->toBe($second->output?->resultMediaId);
    $resource = AdminSurfaceLookup::resource(ResourceEnum::Media);
    $urls = DatabaseNotification::query()->get()->map(static fn (DatabaseNotification $notification): mixed => data_get($notification->getAttribute('data'), 'actions.0.url'))->all();
    expect($urls)->toContain(
        $resource::getUrl('edit', ['record' => $first->output?->resultMediaId]),
        $resource::getUrl('edit', ['record' => $second->output?->resultMediaId]),
    );
});

it('honours the queued metadata choice with existing and concurrently edited metadata', function (bool $overwrite, bool $image, bool $concurrent): void {
    $language = Language::factory()->english()->create();
    $fixture = createImageDoctorExecutionFixture();
    $translation = $fixture['media']->translations()->create([
        'language_id' => $language->getKey(),
        'meta' => ['alt' => 'Original alt', 'caption' => 'Original caption'],
    ]);
    $request = new ImageDoctorRequest('improve', 'Improve this image.', 'en', null, $overwrite);
    Queue::fake();
    QueueImageDoctorRequestAction::run($fixture['context'], $request, $fixture['actor']::class, imageDoctorExecutionModelKey($fixture['actor']));
    Queue::assertPushed(RunImageDoctorJob::class, fn (RunImageDoctorJob $job): bool => $job->overwriteMetadata === $overwrite && $job->uniqueId() === $request->applicationDigest($fixture['context']));

    if ($concurrent) {
        $translation->update(['meta' => ['alt' => 'Concurrent alt', 'caption' => 'Concurrent caption']]);
    }

    app()->instance(ImageDoctor::class, new RecordingImageDoctor(new ImageDoctorResult(
        successful: true,
        altText: 'Generated alt',
        caption: 'Generated caption',
        imageBase64: $image ? 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII=' : null,
        imageMimeType: $image ? 'image/png' : null,
    )));
    $result = ExecuteImageDoctorRequestAction::run($fixture['context'], $request, $fixture['actor']::class, imageDoctorExecutionModelKey($fixture['actor']));
    $meta = $translation->refresh()->getAttribute('meta');
    assert(is_array($meta));
    expect($meta)->toMatchArray([
        'alt' => $overwrite ? 'Generated alt' : ($concurrent ? 'Concurrent alt' : 'Original alt'),
        'caption' => $overwrite ? 'Generated caption' : ($concurrent ? 'Concurrent caption' : 'Original caption'),
    ])->and($result->outcome)->toBe($image ? ImageDoctorExecutionOutcome::Reviewable : ($overwrite ? ImageDoctorExecutionOutcome::Applied : ImageDoctorExecutionOutcome::Refused))
        ->and(Media::query()->whereKeyNot($fixture['media']->getKey())->count())->toBe($image ? 1 : 0);
    $notice = DatabaseNotification::query()->sole()->getAttribute('data');
    if ($image || $overwrite) {
        expect(data_get($notice, 'body'))->toContain($overwrite ? __('capell-ai-orchestrator::media-ai.field_alt') : __('capell-ai-orchestrator::media-ai.metadata_unchanged'));
    } else {
        expect(data_get($notice, 'actions'))->toBeEmpty();
    }
})->with([[true, true, true], [true, false, true], [false, true, true], [false, false, true], [true, true, false], [true, false, false], [false, true, false], [false, false, false]]);

const KEEP_ORIGINAL_PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII=';

/** @return array{page: Page, media: Media, context: ImageDoctorExecutionContext, result: ImageDoctorExecutionResultData} */
function doctorImageInCollection(string $collection): array
{
    Storage::fake('public');
    Language::query()->firstOrCreate(['code' => 'en'], ['name' => 'English', 'locale' => 'en']);
    $page = Page::factory()->create();
    $media = $page->addMedia(UploadedFile::fake()->image('original.jpg', 120, 80))->toMediaCollection($collection, 'public');
    app()->instance(ImageDoctor::class, new RecordingImageDoctor(new ImageDoctorResult(
        successful: true,
        message: 'Background removed.',
        altText: 'A ceramic mug on a white background.',
        imageBase64: KEEP_ORIGINAL_PNG,
        imageMimeType: 'image/png',
        imageFileName: 'edited.png',
    )));

    $context = CaptureImageDoctorExecutionContextAction::run($media, createImageDoctorExecutionActor());
    $result = ExecuteImageDoctorRequestAction::run($context, imageDoctorExecutionRequest('remove_background'));

    return ['page' => $page, 'media' => $media, 'context' => $context, 'result' => $result];
}

it('keeps the original in a one-image slot and saves the edit beside it for the editor to choose', function (): void {
    ['page' => $page, 'media' => $original, 'result' => $result] = doctorImageInCollection(MediaCollectionEnum::Image->value);

    $edit = Media::query()->whereKeyNot($original->getKey())->sole();

    expect($result->outcome)->toBe(ImageDoctorExecutionOutcome::Reviewable)
        ->and(Media::query()->whereKey($original->getKey())->exists())->toBeTrue()
        ->and(Storage::disk('public')->exists($original->getPathRelativeToRoot()))->toBeTrue()
        ->and($page->fresh()?->getMedia(MediaCollectionEnum::Image->value)->modelKeys())->toBe([$original->getKey()])
        ->and($edit->collection_name)->toBe(ImageDoctorEditCollection::NAME)
        ->and($edit->getCustomProperty('capell_media_ai.source_collection'))->toBe(MediaCollectionEnum::Image->value)
        ->and($result->output?->resultMediaId)->toBe($edit->getKey());
});

it('keeps the original and adds the edit to the same collection for a library upload', function (): void {
    ['page' => $page, 'media' => $original, 'result' => $result] = doctorImageInCollection('default');

    expect($result->outcome)->toBe(ImageDoctorExecutionOutcome::Reviewable)
        ->and(Media::query()->whereKey($original->getKey())->exists())->toBeTrue()
        ->and($page->fresh()?->getMedia('default'))->toHaveCount(2);
});

it('does not add a second edit to the separate collection when the same request is applied again', function (): void {
    ['context' => $context] = doctorImageInCollection(MediaCollectionEnum::Image->value);

    // A queue retry replays the same captured request.
    ExecuteImageDoctorRequestAction::run($context, imageDoctorExecutionRequest('remove_background'));

    expect(Media::query()->count())->toBe(2);
});

it('keeps the original in a collection that keeps only its latest few images', function (): void {
    Storage::fake('public');
    Language::query()->firstOrCreate(['code' => 'en'], ['name' => 'English', 'locale' => 'en']);
    Relation::morphMap([LatestTwoGalleryPage::MORPH_ALIAS => LatestTwoGalleryPage::class]);
    $owner = LatestTwoGalleryPage::query()->whereKey(Page::factory()->create()->getKey())->sole();
    throw_unless($owner instanceof LatestTwoGalleryPage, RuntimeException::class, 'Expected the gallery page fixture.');
    $older = Media::query()->whereKey($owner->addMedia(UploadedFile::fake()->image('older.jpg', 120, 80))->toMediaCollection('gallery', 'public')->getKey())->sole();
    $original = Media::query()->whereKey($owner->addMedia(UploadedFile::fake()->image('original.jpg', 120, 80))->toMediaCollection('gallery', 'public')->getKey())->sole();
    app()->instance(ImageDoctor::class, new RecordingImageDoctor(new ImageDoctorResult(
        successful: true,
        message: 'Background removed.',
        imageBase64: KEEP_ORIGINAL_PNG,
        imageMimeType: 'image/png',
        imageFileName: 'edited.png',
    )));

    $result = ExecuteImageDoctorRequestAction::run(
        CaptureImageDoctorExecutionContextAction::run($original, createImageDoctorExecutionActor()),
        imageDoctorExecutionRequest('remove_background'),
    );

    $edit = Media::query()->whereKeyNot([$older->getKey(), $original->getKey()])->sole();

    expect($result->outcome)->toBe(ImageDoctorExecutionOutcome::Reviewable)
        ->and(Media::query()->where('collection_name', 'gallery')->pluck('id')->all())->toEqualCanonicalizing([$older->getKey(), $original->getKey()])
        ->and(Storage::disk('public')->exists($original->getPathRelativeToRoot()))->toBeTrue()
        ->and($edit->collection_name)->toBe(ImageDoctorEditCollection::NAME);
});
