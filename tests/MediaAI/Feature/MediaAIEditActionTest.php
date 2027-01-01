<?php

declare(strict_types=1);

use Capell\Admin\Contracts\Extenders\MediaEditActionExtender;
use Capell\Admin\Filament\Resources\Media\Pages\EditMedia;
use Capell\AIOrchestrator\Actions\RegisterAIOrchestratorModuleAction;
use Capell\AIOrchestrator\Data\AIOrchestratorRunData;
use Capell\AIOrchestrator\Providers\AIOrchestratorServiceProvider;
use Capell\AIOrchestrator\Settings\AIOrchestratorSettings;
use Capell\AIOrchestrator\Support\AIOrchestratorModuleRegistry;
use Capell\Core\Facades\CapellCore;
use Capell\Core\Models\Language;
use Capell\Core\Models\Media as CapellMedia;
use Capell\Core\Models\Page;
use Capell\MediaAI\Actions\CaptureImageDoctorExecutionContextAction;
use Capell\MediaAI\Actions\ExecuteImageDoctorRequestAction;
use Capell\MediaAI\Actions\QueueBatchImageDoctorRequestsAction;
use Capell\MediaAI\Actions\ResolveMediaAIEnabledAction;
use Capell\MediaAI\Contracts\ImageDoctor;
use Capell\MediaAI\Data\ImageDoctorExecutionContext;
use Capell\MediaAI\Data\ImageDoctorRequest;
use Capell\MediaAI\Data\ImageDoctorResult;
use Capell\MediaAI\Filament\MediaAIEditActionExtender;
use Capell\MediaAI\Jobs\RunImageDoctorJob;
use Capell\MediaAI\Support\AIOrchestratorImageDoctor;
use Capell\MediaAI\Support\NullImageDoctor;
use Capell\MediaAI\Tests\Fixtures\AIOrchestratorImageDoctorAction;
use Capell\MediaAI\Tests\Fixtures\AIOrchestratorImageDoctorModule;
use Capell\MediaAI\Tests\Fixtures\RecordingImageDoctor;
use Filament\Models\Contracts\FilamentUser;
use Filament\Notifications\Notification;
use Filament\Panel;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use PHPUnit\Framework\Assert;

beforeEach(function (): void {
    if (
        ! interface_exists(MediaEditActionExtender::class)
        || ! class_exists(EditMedia::class)
    ) {
        test()->markTestSkipped('Capell Admin media edit extension points are not available in this checkout.');
    }

    test()->actingAs(createMediaAIGlobalUser());

    Queue::fake();
    Storage::fake('public');
    config()->set('capell-media-ai.enabled', true);
    config()->set('capell.media.model', CapellMedia::class);
    config()->set('media-library.media_model', CapellMedia::class);
});

function createMediaAIGlobalUser(): Authenticatable&Model
{
    $user = new class extends Authenticatable implements FilamentUser
    {
        /** @use HasFactory<Factory<static>> */
        use HasFactory;

        protected $table = 'users';

        public function canAccessPanel(Panel $panel): bool
        {
            return true;
        }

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
    };

    $user->forceFill([
        'name' => 'Media AIOrchestrator Admin',
        'email' => fake()->unique()->safeEmail(),
        'password' => bcrypt('password'),
    ])->save();

    Relation::morphMap(['test-media-ai-admin-user' => $user::class], merge: true);

    return $user;
}

function createMediaAIReadOnlyUser(): Authenticatable&Model
{
    $user = new class extends Authenticatable implements FilamentUser
    {
        /** @use HasFactory<Factory<static>> */
        use HasFactory;

        protected $table = 'users';

        public function canAccessPanel(Panel $panel): bool
        {
            return true;
        }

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

    $user->forceFill([
        'name' => 'Media AIOrchestrator Read Only',
        'email' => fake()->unique()->safeEmail(),
        'password' => bcrypt('password'),
    ])->save();

    Relation::morphMap(['test-media-ai-read-only-user' => $user::class], merge: true);

    return $user;
}

function createMediaAIImage(): CapellMedia
{
    $page = Page::factory()->create();

    /** @var CapellMedia $media */
    $media = $page
        ->addMedia(UploadedFile::fake()->image('ai-orchestrator.jpg', 32, 32))
        ->toMediaCollection('image');

    return $media;
}

function createMediaAIJob(CapellMedia $media, ?string $instructions = null): RunImageDoctorJob
{
    $actor = auth()->user();
    throw_unless($actor instanceof Model, RuntimeException::class, 'Expected a persisted image doctor actor.');

    return new RunImageDoctorJob(
        CaptureImageDoctorExecutionContextAction::run($media, $actor),
        'improve',
        $instructions ?? 'Improve it.',
        'en',
        'image-model',
        $actor::class,
        mediaAIModelKey($actor),
    );
}

function mediaAIModelKey(Model $model): int|string
{
    $key = $model->getKey();

    if (! is_int($key) && ! is_string($key)) {
        throw new RuntimeException('Expected an integer or string model key.');
    }

    return $key;
}

function mediaAIConfiguredImageDoctor(): ImageDoctor
{
    app()->forgetInstance(ImageDoctor::class);
    $doctor = resolve(ImageDoctor::class);

    throw_unless($doctor instanceof ImageDoctor, RuntimeException::class, 'Expected an image doctor implementation.');

    return $doctor;
}

it('registers a media edit action extender when enabled', function (): void {
    expect(collect(app()->tagged(MediaEditActionExtender::TAG))
        ->contains(fn (object $extender): bool => $extender instanceof MediaAIEditActionExtender))
        ->toBeTrue();
});

it('does not register a media edit action extender when disabled', function (): void {
    $registeredBefore = collect(app()->tagged(MediaEditActionExtender::TAG))
        ->filter(fn (object $extender): bool => $extender instanceof MediaAIEditActionExtender)
        ->count();

    config()->set('capell-media-ai.enabled', false);

    new AIOrchestratorServiceProvider(app())->registeringPackage();

    expect(collect(app()->tagged(MediaEditActionExtender::TAG))
        ->filter(fn (object $extender): bool => $extender instanceof MediaAIEditActionExtender)
        ->count())
        ->toBe($registeredBefore);
});

/** @param  array<string, bool>  $prompts */
function fakeMediaAISettings(array $prompts): void
{
    AIOrchestratorSettings::fake([
        'page_content_generator' => true,
        'page_title_suggestions' => true,
        'ai_creator' => true,
        'ai_provider' => 'openai',
        'ai_model' => 'gpt-4o',
        'ai_api_key' => '',
        'image_provider' => 'openai',
        'image_model' => 'dall-e-3',
        'image_default_size' => '1024x1024',
        'prompts' => $prompts,
    ]);
}

it('hides the doctor action and keeps the image doctor unbound when the AI settings switch is off', function (): void {
    fakeMediaAISettings(['media_ai' => false]);

    expect(ResolveMediaAIEnabledAction::run())->toBeFalse();

    Livewire::test(EditMedia::class, [
        'record' => createMediaAIImage()->getRouteKey(),
    ])
        ->assertSuccessful()
        ->assertActionHidden('doctor-image');

    config()->set('capell-media-ai.image_doctor.driver', 'ai_orchestrator');
    app()->forgetInstance(ImageDoctor::class);

    Assert::assertInstanceOf(NullImageDoctor::class, resolve(ImageDoctor::class));
});

it('keeps image editing on for installs that never saved the switch', function (): void {
    fakeMediaAISettings(['title_generation' => true]);

    expect(ResolveMediaAIEnabledAction::run())->toBeTrue();

    config()->set('capell-media-ai.enabled', false);

    expect(ResolveMediaAIEnabledAction::run())->toBeFalse();
});

it('hides the doctor action, with no disabled button or explanation, until an image service is connected', function (): void {
    Assert::assertInstanceOf(NullImageDoctor::class, resolve(ImageDoctor::class));

    Livewire::test(EditMedia::class, [
        'record' => createMediaAIImage()->getRouteKey(),
    ])
        ->assertSuccessful()
        ->assertActionHidden('doctor-image')
        ->assertDontSee('not connected to an image editing service');
});

it('requires the configured ai orchestrator capability before selecting the adapter', function (): void {
    config()->set('capell-media-ai.image_doctor.driver', 'ai_orchestrator');
    CapellCore::registerPackage(
        'capell-app/ai-orchestrator',
        path: realpath(__DIR__ . '/../../../ai-orchestrator') ?: null,
    );
    CapellCore::forcePackageInstalled('capell-app/ai-orchestrator');
    app()->instance(AIOrchestratorModuleRegistry::class, new AIOrchestratorModuleRegistry);

    $unready = mediaAIConfiguredImageDoctor();

    if (! $unready instanceof NullImageDoctor) {
        throw new RuntimeException('Expected the null image doctor until the AI Orchestrator capability is registered.');
    }

    expect($unready->diagnostic())->toContain('media-ai:doctor-image');

    RegisterAIOrchestratorModuleAction::run(new AIOrchestratorImageDoctorModule);

    expect(mediaAIConfiguredImageDoctor())->toBeInstanceOf(AIOrchestratorImageDoctor::class);
});

it('returns a localized failure result from the null image doctor', function (): void {
    $result = (new NullImageDoctor)->doctor(
        createMediaAIImage(),
        new ImageDoctorRequest(
            operation: 'improve',
            instructions: 'Try the default image doctor.',
        ),
    );

    expect($result->successful)->toBeFalse()
        ->and($result->message)->toBe(__('capell-ai-orchestrator::media-ai.not_configured'));
});

it('queues image doctor requests for the configured ai-orchestrator implementation', function (): void {
    app()->setLocale('cy');
    Queue::fake();
    config()->set('capell-media-ai.image_doctor.model', 'image-editor');

    $doctor = new RecordingImageDoctor;
    app()->instance(ImageDoctor::class, $doctor);

    $media = createMediaAIImage();

    Livewire::test(EditMedia::class, [
        'record' => $media->getRouteKey(),
    ])
        ->assertSuccessful()
        ->callAction('doctor-image', [
            'operation' => 'remove_background',
            'instructions' => 'Remove the background and keep the subject sharp.',
        ])
        ->assertHasNoActionErrors()
        ->assertNotified();

    Queue::assertPushed(RunImageDoctorJob::class, fn (RunImageDoctorJob $job): bool => $job->context->mediaId === $media->getKey()
        && $job->context->sourceDigest !== ''
        && $job->context->actorKey === auth()->id()
        && $job->operation === 'remove_background'
        && $job->instructions === 'Remove the background and keep the subject sharp.'
        && $job->locale === 'cy'
        && $job->model === 'image-editor');

    expect($doctor->media)->toBeNull()
        ->and($doctor->request)->toBeNull();
});

it('queues batch doctor requests for image records missing localized alt text', function (): void {
    app()->instance(ImageDoctor::class, new RecordingImageDoctor);
    $language = Language::factory()->english()->create();
    $missingAltImage = createMediaAIImage();
    $existingAltImage = createMediaAIImage();

    $existingAltImage->translations()->create([
        'language_id' => $language->getKey(),
        'meta' => [
            'alt' => 'Existing localized alt text.',
        ],
    ]);

    $page = Page::factory()->create();
    $page
        ->addMedia(UploadedFile::fake()->create('document.pdf', 64, 'application/pdf'))
        ->toMediaCollection('documents');

    $queued = QueueBatchImageDoctorRequestsAction::run(
        operation: 'improve',
        instructions: 'Generate accessible alt text.',
        locale: 'en',
        limit: 10,
        missingAltOnly: true,
        model: 'batch-model',
    );

    expect($queued)->toBe(1);

    Queue::assertPushed(RunImageDoctorJob::class, fn (RunImageDoctorJob $job): bool => $job->context->mediaId === $missingAltImage->getKey()
        && $job->operation === 'improve'
        && $job->instructions === 'Generate accessible alt text.'
        && $job->locale === 'en'
        && $job->model === 'batch-model');

    Queue::assertNotPushed(RunImageDoctorJob::class, fn (RunImageDoctorJob $job): bool => $job->context->mediaId === $existingAltImage->getKey());
});

it('asks for image texts in the language they are saved in, not in the language of the admin', function (): void {
    $german = Language::factory()->german(isDefault: true)->createOne();
    $doctor = new RecordingImageDoctor(new ImageDoctorResult(successful: true, altText: 'Ein Tisch aus Eiche.'));
    app()->instance(ImageDoctor::class, $doctor);
    $image = createMediaAIImage();
    $actor = auth()->user();
    throw_unless($actor instanceof Authenticatable, RuntimeException::class, 'Expected a signed-in media user.');

    ExecuteImageDoctorRequestAction::run(
        CaptureImageDoctorExecutionContextAction::run($image, $actor),
        new ImageDoctorRequest(operation: 'improve', instructions: 'Describe the image.', locale: 'en'),
    );

    expect($doctor->request?->locale)->toBe('de')
        ->and($image->translations()->sole()->getAttribute('language_id'))->toBe($german->getKey());
});

it('does not queue images again whose text was saved in the default language', function (): void {
    app()->instance(ImageDoctor::class, new RecordingImageDoctor);
    $german = Language::factory()->german(isDefault: true)->createOne();
    createMediaAIImage()->translations()->create(['language_id' => $german->getKey(), 'meta' => ['alt' => 'Ein Tisch aus Eiche.']]);

    expect(QueueBatchImageDoctorRequestsAction::run(instructions: 'Generate accessible alt text.', locale: 'en'))->toBe(0);
});

it('can queue batch doctor requests for every image record when requested', function (): void {
    app()->instance(ImageDoctor::class, new RecordingImageDoctor);
    $firstImage = createMediaAIImage();
    $secondImage = createMediaAIImage();

    $queued = QueueBatchImageDoctorRequestsAction::run(
        operation: 'upscale',
        instructions: 'Upscale catalogue images.',
        limit: 1,
        missingAltOnly: false,
    );

    expect($queued)->toBe(1);

    Queue::assertPushed(RunImageDoctorJob::class, fn (RunImageDoctorJob $job): bool => $job->context->mediaId === $firstImage->getKey()
        && $job->operation === 'upscale');

    Queue::assertNotPushed(RunImageDoctorJob::class, fn (RunImageDoctorJob $job): bool => $job->context->mediaId === $secondImage->getKey());
});

it('runs image doctor requests through the configured ai-orchestrator capability', function (): void {
    if (! class_exists(AIOrchestratorModuleRegistry::class)) {
        test()->markTestSkipped('AI Orchestrator is not available in this checkout.');
    }

    app()->singleton(AIOrchestratorModuleRegistry::class, fn (): AIOrchestratorModuleRegistry => new AIOrchestratorModuleRegistry);
    RegisterAIOrchestratorModuleAction::run(new AIOrchestratorImageDoctorModule);
    AIOrchestratorImageDoctorAction::$lastRun = null;
    AIOrchestratorImageDoctorAction::$shouldFail = false;

    $media = createMediaAIImage();
    $result = (new AIOrchestratorImageDoctor)->doctor(
        $media,
        new ImageDoctorRequest(
            operation: 'restore',
            instructions: 'Restore scratches while preserving the original crop.',
            locale: 'fr',
            model: 'restore-model',
        ),
    );
    $lastRun = AIOrchestratorImageDoctorAction::lastRun();

    expect($result->successful)->toBeTrue()
        ->and($result->message)->toBe('Doctor finished through AI Orchestrator')
        ->and($result->altText)->toBe('Restored archival portrait.')
        ->and($result->caption)->toBe('Archival portrait restored while preserving the original crop.')
        ->and($lastRun)->toBeInstanceOf(AIOrchestratorRunData::class);
    throw_unless($lastRun instanceof AIOrchestratorRunData, RuntimeException::class, 'Expected AI Orchestrator run data.');
    $mediaContext = $lastRun->context['media'] ?? null;
    throw_unless(is_array($mediaContext), RuntimeException::class, 'Expected AI Orchestrator media context.');

    expect($lastRun->moduleKey)->toBe('media-ai')
        ->and($lastRun->capabilityKey)->toBe('doctor-image')
        ->and($lastRun->context['operation'])->toBe('restore')
        ->and($lastRun->context['instructions'])->toBe('Restore scratches while preserving the original crop.')
        ->and($lastRun->context['locale'])->toBe('fr')
        ->and($lastRun->context['model'])->toBe('restore-model')
        ->and($mediaContext['id'])->toBe($media->getKey());
});

it('does not depend on producer-owned pricing for image doctor requests', function (): void {
    if (! class_exists(AIOrchestratorModuleRegistry::class)) {
        test()->markTestSkipped('AI Orchestrator is not available in this checkout.');
    }

    app()->singleton(AIOrchestratorModuleRegistry::class, fn (): AIOrchestratorModuleRegistry => new AIOrchestratorModuleRegistry);
    RegisterAIOrchestratorModuleAction::run(new AIOrchestratorImageDoctorModule);
    AIOrchestratorImageDoctorAction::$lastRun = null;
    $result = (new AIOrchestratorImageDoctor)->doctor(
        createMediaAIImage(),
        new ImageDoctorRequest(
            operation: 'improve',
            instructions: 'Improve this image.',
            model: 'image-model',
        ),
    );

    expect($result->successful)->toBeTrue()
        ->and(AIOrchestratorImageDoctorAction::lastRun())->toBeInstanceOf(AIOrchestratorRunData::class);
});

it('uses unique queue locks for identical image doctor requests', function (): void {
    $firstMedia = createMediaAIImage();
    $secondMedia = createMediaAIImage();
    $first = createMediaAIJob($firstMedia);
    $duplicate = createMediaAIJob($firstMedia);
    $different = createMediaAIJob($secondMedia);

    Assert::assertInstanceOf(ShouldBeUnique::class, $first);
    Assert::assertInstanceOf(ShouldBeEncrypted::class, $first);

    expect($first->uniqueId())->toBe($duplicate->uniqueId())
        ->and($first->uniqueId())->not->toBe($different->uniqueId());
});

it('normalizes instructions into a deterministic application digest', function (): void {
    $media = createMediaAIImage();
    $normalized = createMediaAIJob($media, 'Improve the image now.');
    $irregularWhitespace = createMediaAIJob($media, "  Improve\tthe image\nnow.  ");
    $differentModel = new RunImageDoctorJob(
        $normalized->context,
        'improve',
        'Improve the image now.',
        'en',
        'another-model',
        $normalized->notifiableClass,
        $normalized->notifiableKey,
    );

    expect($normalized->uniqueId())->toBe($irregularWhitespace->uniqueId())
        ->and($normalized->applicationDigest)->toBe($normalized->uniqueId())
        ->and($normalized->uniqueId())->not->toBe($differentModel->uniqueId());
});

it('bounds image doctor instructions by characters and encoded bytes', function (string $instructions): void {
    expect(fn (): ImageDoctorRequest => new ImageDoctorRequest('improve', $instructions))
        ->toThrow(InvalidArgumentException::class, 'exceed');
})->with([
    'characters' => str_repeat('a', ImageDoctorRequest::MAX_INSTRUCTION_CHARACTERS + 1),
    'bytes' => str_repeat('😀', 3000),
]);

it('rejects source media changed after dispatch before calling the provider', function (): void {
    $doctor = new RecordingImageDoctor;
    app()->instance(ImageDoctor::class, $doctor);
    $media = createMediaAIImage();
    $job = createMediaAIJob($media);

    Storage::disk($media->disk)->put($media->getPathRelativeToRoot(), 'replaced source bytes');

    expect(fn () => $job->handle())
        ->toThrow(RuntimeException::class, 'source media changed');

    expect($doctor->media)->toBeNull();
});

it('rejects media moved to another owner after dispatch before calling the provider', function (): void {
    $doctor = new RecordingImageDoctor;
    app()->instance(ImageDoctor::class, $doctor);
    $media = createMediaAIImage();
    $job = createMediaAIJob($media);
    $otherPage = Page::factory()->create();

    $media->forceFill(['model_id' => $otherPage->getKey()])->save();

    expect(fn () => $job->handle())
        ->toThrow(RuntimeException::class, 'source media changed');

    expect($doctor->media)->toBeNull();
});

it('rejects jobs whose actor no longer exists before calling the provider', function (): void {
    $doctor = new RecordingImageDoctor;
    app()->instance(ImageDoctor::class, $doctor);
    $job = createMediaAIJob(createMediaAIImage());
    $actor = auth()->user();
    throw_unless($actor instanceof Model, RuntimeException::class);
    $actor->delete();

    expect(fn () => $job->handle())
        ->toThrow(RuntimeException::class, 'actor no longer exists');

    expect($doctor->media)->toBeNull();
});

it('rechecks the actor media permission at execution time', function (): void {
    $doctor = new RecordingImageDoctor;
    app()->instance(ImageDoctor::class, $doctor);
    $media = createMediaAIImage();
    $authorizedContext = createMediaAIJob($media)->context;
    $readOnlyActor = createMediaAIReadOnlyUser();
    $readOnlyActorKey = mediaAIModelKey($readOnlyActor);
    $context = new ImageDoctorExecutionContext(
        mediaId: $authorizedContext->mediaId,
        mediaUuid: $authorizedContext->mediaUuid,
        ownerType: $authorizedContext->ownerType,
        ownerKey: $authorizedContext->ownerKey,
        siteKey: $authorizedContext->siteKey,
        sourceDigest: $authorizedContext->sourceDigest,
        actorClass: $readOnlyActor::class,
        actorKey: $readOnlyActorKey,
    );
    $job = new RunImageDoctorJob($context, 'improve', 'Improve it.', 'en', null, $readOnlyActor::class, $readOnlyActorKey);

    expect(fn () => $job->handle())
        ->toThrow(RuntimeException::class, 'no longer authorized');

    expect($doctor->media)->toBeNull();
});

it('rejects image doctor instructions that escape the bounded media capability', function (string $instructions): void {
    expect(fn (): ImageDoctorRequest => new ImageDoctorRequest('improve', $instructions))
        ->toThrow(InvalidArgumentException::class);
})->with([
    'binary output request' => 'Return the edited image as base64.',
    'filesystem request' => 'Write the finished image to /tmp/proof.png.',
    'publication request' => 'Publish this image and make it go live.',
    'fabricated preview evidence' => 'Fabricate a website screenshot as preview evidence.',
]);

it('does not read or dispatch batch sources the actor cannot update', function (): void {
    app()->instance(ImageDoctor::class, new RecordingImageDoctor);
    $media = createMediaAIImage();
    Storage::disk($media->disk)->delete($media->getPathRelativeToRoot());
    $actor = createMediaAIReadOnlyUser();

    $queued = QueueBatchImageDoctorRequestsAction::run(
        operation: 'improve',
        instructions: 'Generate accessible alt text.',
        locale: 'en',
        limit: 10,
        missingAltOnly: false,
        actor: $actor,
    );

    expect($queued)->toBe(0);
    Queue::assertNotPushed(RunImageDoctorJob::class);
});

it('validates instruction size in the media action before dispatch', function (): void {
    app()->instance(ImageDoctor::class, new RecordingImageDoctor);
    $media = createMediaAIImage();

    Livewire::test(EditMedia::class, ['record' => $media->getRouteKey()])
        ->assertSuccessful()
        ->callAction('doctor-image', [
            'operation' => 'improve',
            'instructions' => str_repeat('😀', 3000),
        ])
        ->assertHasActionErrors(['instructions']);

    Queue::assertNotPushed(RunImageDoctorJob::class);
});

it('logs ai-orchestrator image doctor provider failures before returning a safe failure', function (): void {
    if (! class_exists(AIOrchestratorModuleRegistry::class)) {
        test()->markTestSkipped('AI Orchestrator is not available in this checkout.');
    }

    app()->singleton(AIOrchestratorModuleRegistry::class, fn (): AIOrchestratorModuleRegistry => new AIOrchestratorModuleRegistry);
    RegisterAIOrchestratorModuleAction::run(new AIOrchestratorImageDoctorModule);
    AIOrchestratorImageDoctorAction::$lastRun = null;
    AIOrchestratorImageDoctorAction::$shouldFail = true;
    $log = Log::spy();

    $media = createMediaAIImage();

    try {
        $result = (new AIOrchestratorImageDoctor)->doctor(
            $media,
            new ImageDoctorRequest(
                operation: 'restore',
                instructions: 'Restore scratches while preserving the original crop.',
            ),
        );
    } finally {
        AIOrchestratorImageDoctorAction::$shouldFail = false;
    }

    expect($result->successful)->toBeFalse()
        ->and($result->message)->toBe(__('capell-ai-orchestrator::media-ai.provider_failed'));

    $log->shouldHaveReceived('warning')
        ->once()
        ->with('capell-media-ai: ai orchestrator image doctor failed.', Mockery::on(
            fn (array $context): bool => $context['exception'] === RuntimeException::class
                && $context['media_id'] === $media->getKey()
                && $context['operation'] === 'restore'
                && $context['module'] === 'media-ai'
                && $context['capability'] === 'doctor-image',
        ));
});

it('rejects crafted image doctor operations before calling the provider', function (): void {
    $doctor = new RecordingImageDoctor;
    app()->instance(ImageDoctor::class, $doctor);

    Livewire::test(EditMedia::class, [
        'record' => createMediaAIImage()->getRouteKey(),
    ])
        ->assertSuccessful()
        ->callAction('doctor-image', [
            'operation' => 'delete_everything',
            'instructions' => 'Crafted payload.',
        ])
        ->assertHasActionErrors(['operation']);

    expect($doctor->media)->toBeNull()
        ->and($doctor->request)->toBeNull();
});

it('leaves image doctor provider failures to the queued job', function (): void {
    $doctor = new RecordingImageDoctor(ImageDoctorResult::failure(__('capell-ai-orchestrator::media-ai.not_configured')));
    app()->instance(ImageDoctor::class, $doctor);

    $media = createMediaAIImage();

    Livewire::test(EditMedia::class, [
        'record' => $media->getRouteKey(),
    ])
        ->assertSuccessful()
        ->callAction('doctor-image', [
            'operation' => 'improve',
            'instructions' => 'Try the configured image doctor.',
        ])
        ->assertHasNoActionErrors()
        ->assertNotified(
            Notification::make('capell_media_ai_image_doctor_queued')
                ->title(__('capell-ai-orchestrator::media-ai.queued'))
                ->success(),
        );

    Queue::assertPushed(RunImageDoctorJob::class, fn (RunImageDoctorJob $job): bool => $job->context->mediaId === $media->getKey()
        && $job->operation === 'improve'
        && $job->instructions === 'Try the configured image doctor.');

    expect($doctor->media)->toBeNull()
        ->and($doctor->request)->toBeNull();
});

it('authorizes doctor requests against the media update policy', function (): void {
    $media = createMediaAIImage();
    test()->actingAs(createMediaAIReadOnlyUser());

    $action = (new MediaAIEditActionExtender)->getHeaderActions(new EditMedia)[0];

    expect($action->record($media)->isAuthorized())->toBeFalse();
});

it('caps an explicit batch limit at the configured maximum', function (): void {
    app()->instance(ImageDoctor::class, new RecordingImageDoctor);
    config()->set('capell-media-ai.image_doctor.batch.max_limit', 2);
    createMediaAIImage();
    createMediaAIImage();
    createMediaAIImage();

    $queued = QueueBatchImageDoctorRequestsAction::run(instructions: 'Describe the image.', limit: 100000, missingAltOnly: false);

    expect($queued)->toBe(2);
    Queue::assertPushed(RunImageDoctorJob::class, 2);
});

it('stops queueing paid batch requests once the actor reaches the daily quota', function (): void {
    app()->instance(ImageDoctor::class, new RecordingImageDoctor);
    config()->set('capell-media-ai.image_doctor.batch.daily_quota_per_actor', 3);
    createMediaAIImage();
    createMediaAIImage();

    // Distinct instructions give each run distinct request digests, so no queued job is
    // suppressed as a duplicate and every queued request is a separate paid call.
    expect(QueueBatchImageDoctorRequestsAction::run(instructions: 'Describe the image.', limit: 2, missingAltOnly: false))->toBe(2)
        ->and(QueueBatchImageDoctorRequestsAction::run(instructions: 'Write a caption.', limit: 2, missingAltOnly: false))->toBe(1);

    expect(fn (): int => QueueBatchImageDoctorRequestsAction::run(instructions: 'Describe the scene.', limit: 2, missingAltOnly: false))
        ->toThrow(RuntimeException::class, 'batch allowance for the last 24 hours');

    Queue::assertPushed(RunImageDoctorJob::class, 3);
});

it('claims the daily allowance atomically when another batch spends it at the same time', function (): void {
    app()->instance(ImageDoctor::class, new RecordingImageDoctor);
    config()->set('capell-media-ai.image_doctor.batch.daily_quota_per_actor', 3);
    createMediaAIImage();
    createMediaAIImage();
    createMediaAIImage();
    $actor = auth()->user();
    throw_unless($actor instanceof Model, RuntimeException::class, 'Expected an authenticated actor.');
    $actorKey = $actor->getKey();
    throw_unless(is_int($actorKey) || is_string($actorKey), RuntimeException::class, 'Expected a stable actor key.');
    $quotaKey = sprintf('capell-media-ai:image-doctor-batch:%s:%s', $actor::class, $actorKey);

    // Whenever this batch loads an image, a concurrent batch for the same actor claims
    // one unit of the shared allowance the same atomic way.
    $concurrentClaims = 0;
    CapellMedia::retrieved(function () use ($quotaKey, &$concurrentClaims): void {
        if (RateLimiter::increment($quotaKey, 86400) <= 3) {
            $concurrentClaims++;

            return;
        }

        RateLimiter::decrement($quotaKey, 86400);
    });

    $queued = QueueBatchImageDoctorRequestsAction::run(instructions: 'Describe the image.', limit: 3, missingAltOnly: false);

    expect($queued)->toBeLessThan(3)
        ->and(RateLimiter::attempts($quotaKey))->toBe(3)
        ->and($queued + $concurrentClaims)->toBe(3);
    Queue::assertPushed(RunImageDoctorJob::class, $queued);
});

it('refuses to queue image work when the atomic increment crosses the rate limit', function (): void {
    app()->instance(ImageDoctor::class, new RecordingImageDoctor);
    config()->set('capell-media-ai.image_doctor.rate_limit.max_attempts', 2);
    $media = createMediaAIImage();
    Queue::fake();
    RateLimiter::shouldReceive('tooManyAttempts')->andReturnFalse()->byDefault();
    RateLimiter::shouldReceive('hit')->once()->andReturn(3);
    RateLimiter::shouldReceive('for')->andReturnNull()->byDefault();
    RateLimiter::shouldReceive('availableIn')->andReturn(60);

    Livewire::test(EditMedia::class, ['record' => $media->getRouteKey()])
        ->callAction('doctor-image', ['operation' => 'improve', 'instructions' => 'Improve the image.'])
        ->assertHasNoActionErrors()
        ->assertNotified((string) __('capell-ai-orchestrator::media-ai.rate_limited', ['seconds' => 60]));

    Queue::assertNothingPushed();
});
