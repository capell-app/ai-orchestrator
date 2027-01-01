<?php

declare(strict_types=1);

namespace Capell\AIOrchestrator\Actions;

use Capell\AIOrchestrator\Data\AiAssistantGenerationData;
use Capell\AIOrchestrator\Enums\AiGenerationRequestStatus;
use Capell\AIOrchestrator\Exceptions\AiQueueMissingException;
use Capell\AIOrchestrator\Jobs\RunAiAssistantGenerationJob;
use Capell\AIOrchestrator\Models\AiGenerationRequest;
use Capell\AIOrchestrator\Support\Ai\AiQueue;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;

/** @method static AiGenerationRequest run(AiAssistantGenerationData $data, bool $again = false) */
final class QueueAiAssistantGenerationAction
{
    use AsFake;
    use AsObject;

    /** @param  bool  $again  somebody wants other suggestions than the finished ones for the same page text and choices */
    public function handle(AiAssistantGenerationData $data, bool $again = false): AiGenerationRequest
    {
        $payload = $this->payload($data);
        $fingerprint = hash('sha256', json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));

        // Checked first: a request nobody can work on must not be left behind as "queued".
        if (! $this->isAnswered($fingerprint, $again)) {
            $this->assertAsynchronousProductionQueue();
        }

        AiGenerationRequest::query()
            ->where('fingerprint', $fingerprint)
            ->where(static fn (Builder $query): Builder => $query
                ->where('expires_at', '<=', now())
                ->when($again, static fn (Builder $query): Builder => $query->orWhere('status', AiGenerationRequestStatus::Completed)))
            ->delete();

        $request = AiGenerationRequest::query()->firstOrCreate(
            ['fingerprint' => $fingerprint],
            [
                'status' => AiGenerationRequestStatus::Queued,
                'site_id' => $data->siteId,
                'payload' => $payload,
                'expires_at' => now()->addDay(),
            ],
        );

        $shouldDispatch = $request->wasRecentlyCreated;

        if ($request->status === AiGenerationRequestStatus::Failed) {
            $request->update([
                'status' => AiGenerationRequestStatus::Queued,
                'error_message' => null,
                'expires_at' => now()->addDay(),
            ]);
            $shouldDispatch = true;
        }

        if (in_array($request->status, [AiGenerationRequestStatus::Queued, AiGenerationRequestStatus::Running], true)
            && $request->updated_at?->lte(now()->subMinutes(5)) === true) {
            $request->update([
                'status' => AiGenerationRequestStatus::Queued,
                'error_message' => null,
            ]);
            $shouldDispatch = true;
        }

        if ($shouldDispatch) {
            $requestKey = $request->getKey();
            $job = new RunAiAssistantGenerationJob(is_int($requestKey) ? $requestKey : 0);

            dispatch($job->onConnection(AiQueue::connection())->onQueue(AiQueue::name()));
            $request->refresh();
        }

        return $request;
    }

    /**
     * @return array<string, mixed>
     */
    private function payload(AiAssistantGenerationData $data): array
    {
        $actor = $data->actor;
        $actorKey = $actor instanceof Model ? $actor->getKey() : null;

        return [
            'fields' => array_values($data->fields),
            'content' => $data->content,
            'current_title' => $data->currentTitle,
            'current_meta' => $data->currentMeta,
            'keywords' => $data->keywords,
            'page_id' => $data->pageId,
            'page_type' => $data->pageType,
            'site_id' => $data->siteId,
            'language_id' => $data->languageId,
            'title_include_current' => $data->titleIncludeCurrent,
            'content_refactor' => $data->contentRefactor,
            'content_target_length' => $data->contentTargetLength,
            'meta_include_current' => $data->metaIncludeCurrent,
            'actor_type' => $actor instanceof Model ? $actor::class : null,
            'actor_id' => is_int($actorKey) || is_string($actorKey) ? $actorKey : null,
        ];
    }

    /** An answer that is there already is shown without asking the queue for anything. */
    private function isAnswered(string $fingerprint, bool $again): bool
    {
        return ! $again && AiGenerationRequest::query()
            ->where('fingerprint', $fingerprint)
            ->where('status', AiGenerationRequestStatus::Completed)
            ->where('expires_at', '>', now())
            ->exists();
    }

    private function assertAsynchronousProductionQueue(): void
    {
        throw_if(
            AiQueue::runsAtOnce() && ! app()->environment(['local', 'testing']),
            AiQueueMissingException::class,
            __('capell-ai-orchestrator::package.ai_assistant_needs_queue', ['command' => AiQueue::workerCommand()]),
        );
    }
}
