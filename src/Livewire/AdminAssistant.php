<?php

declare(strict_types=1);

namespace Capell\AIOrchestrator\Livewire;

use Capell\AIOrchestrator\Actions\PageQuestions\AskAboutPageAction;
use Capell\AIOrchestrator\Actions\PageQuestions\ReadPageAnswerAction;
use Capell\AIOrchestrator\Actions\PageQuestions\StopPageQuestionAction;
use Capell\AIOrchestrator\Data\PageQuestions\PageQuestionData;
use Capell\AIOrchestrator\Enums\PageQuestionProblem;
use Capell\AIOrchestrator\Exceptions\PageQuestionRefusedException;
use Capell\AIOrchestrator\Support\Ai\AiConnection;
use Capell\AIOrchestrator\Support\Ai\PrismProvider;
use Capell\AIOrchestrator\Support\Assistant\AdminAssistantAccess;
use Capell\AIOrchestrator\Support\Assistant\AdminNames;
use Capell\AIOrchestrator\Support\Assistant\AdminPlaces;
use Capell\AIOrchestrator\Support\Assistant\AssistantConversation;
use Capell\AIOrchestrator\Support\Assistant\AssistantWords;
use Filament\Facades\Filament;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Model;
use Livewire\Attributes\Renderless;
use Livewire\Component;

/**
 * The assistant on every admin screen: it answers questions and finds screens and pages. It has no way to change
 * anything, and keeps nothing: the conversation is in the browser.
 */
final class AdminAssistant extends Component
{
    public function render(): View
    {
        return view('capell-ai-orchestrator::livewire.admin-assistant', [
            'shown' => $shown = AdminAssistantAccess::shown(),
            'sent' => $shown ? $this->whatIsSent() : '',
            'session' => $shown ? AssistantConversation::mark() : '',
        ]);
    }

    /**
     * @param  array<array-key, mixed>  $earlier  what was said before, as the browser kept it
     * @return array{id?: int, problem?: string}
     */
    #[Renderless]
    public function askAssistant(string $question, array $earlier = []): array
    {
        $person = $this->personAsking();

        if (! AiConnection::answersPageQuestions()) {
            return ['problem' => AssistantWords::gone()];
        }

        try {
            return ['id' => AskAboutPageAction::run($person, new PageQuestionData(
                question: $question,
                page: resolve(AdminNames::class)->text($question),
                earlier: $this->turns($earlier),
                finds: true,
            ))];
        } catch (PageQuestionRefusedException $pageQuestionRefusedException) {
            return ['problem' => AssistantWords::problem($pageQuestionRefusedException->problem, $pageQuestionRefusedException->explanation)];
        }
    }

    /** @return array{waiting?: true, problem?: string, answer?: string, suggestions?: list<array{label: string, text: string}>, places?: list<array{title: string, about: string, url: string, isNamed: bool}>, nothingFound?: bool} */
    #[Renderless]
    public function readAssistantAnswer(int $questionId): array
    {
        $answer = ReadPageAnswerAction::run($this->personAsking(), $questionId);

        if ($answer->waiting) {
            return ['waiting' => true];
        }

        if ($answer->problem instanceof PageQuestionProblem) {
            return ['problem' => AssistantWords::problem($answer->problem, $answer->explanation)];
        }

        $places = $answer->searches === [] ? [] : resolve(AdminPlaces::class)->of($answer->searches);

        return [
            'answer' => $answer->answer,
            'suggestions' => $answer->suggestions,
            'places' => $places,
            'nothingFound' => $answer->searches !== [] && $places === [],
        ];
    }

    #[Renderless]
    public function stopAssistant(int $questionId): void
    {
        StopPageQuestionAction::run($this->personAsking(), $questionId);
    }

    /** The names can be of several sites, so contact details are always hidden, also where one site has that switched off. */
    private function whatIsSent(): string
    {
        $provider = resolve(PrismProvider::class);

        return $provider->hidesContactDetails(null)
            ? (string) __('capell-ai-orchestrator::assistant.sent_masked', ['service' => $provider->serviceName()])
            : (string) __('capell-ai-orchestrator::assistant.sent_unmasked', ['service' => $provider->serviceName()]);
    }

    /** Rights can be taken away while the panel is open. */
    private function personAsking(): Authenticatable&Model
    {
        $person = Filament::auth()->user();

        throw_unless($person instanceof Model && AdminAssistantAccess::isCapellPanel() && AdminAssistantAccess::mayAsk(), AuthorizationException::class);

        return $person;
    }

    /**
     * @param  array<array-key, mixed>  $earlier
     * @return list<array{question: string, answer: string}>
     */
    private function turns(array $earlier): array
    {
        $turns = [];

        foreach ($earlier as $turn) {
            $asked = is_array($turn) ? ($turn['question'] ?? null) : null;
            $answered = is_array($turn) ? ($turn['answer'] ?? null) : null;

            if (is_string($asked) && is_string($answered)) {
                $turns[] = ['question' => $asked, 'answer' => $answered];
            }
        }

        return $turns;
    }
}
