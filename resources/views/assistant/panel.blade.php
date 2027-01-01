@php
    use Illuminate\Support\Js;
@endphp

{{--
    The assistant's panel, the same one on every admin screen and in the visual editor. `$place` says which: "admin" or
    "editor". Livewire leaves it alone. The conversation is kept in this browser tab, and goes when the person signs out.
--}}
<aside
    wire:ignore
    wire:key="capell-assistant-{{ $place }}"
    x-data="window.capellAssistant({{ Js::from([
        'place' => $place,
        'session' => $session,
        'apart' => $apart ?? '',
        'signOutUrl' => $signOutUrl,
        'slow' => __('capell-ai-orchestrator::assistant.slow'),
        'reading' => $reading,
        'writing' => __('capell-ai-orchestrator::assistant.writing'),
        'stopped' => __('capell-ai-orchestrator::assistant.stopped'),
        'noAnswer' => __('capell-ai-orchestrator::assistant.problem_no_answer'),
        'notChanged' => __('capell-ai-orchestrator::assistant.not_changed'),
        'openPlace' => __('capell-ai-orchestrator::assistant.open_place'),
        'leftOut' => __('capell-ai-orchestrator::assistant.left_out'),
    ]) }})"
    x-show="open"
    x-cloak
    x-bind:data-open="open ? 'true' : 'false'"
    x-on:capell-ai-assistant-toggle.window="$event.detail.place === place && (open ? close() : show())"
    x-on:capell-ai-assistant-hide.window="$event.detail.place === place && open && hide()"
    x-on:keydown.escape.stop.prevent="close()"
    tabindex="-1"
    class="capell-assistant"
    data-capell-assistant="{{ $place }}"
    data-capell-content-lock-exempt
    id="capell-assistant-{{ $place }}"
    aria-labelledby="capell-assistant-{{ $place }}-title"
>
    <div class="capell-assistant-header">
        <div>
            <h3 id="capell-assistant-{{ $place }}-title">
                {{ __('capell-ai-orchestrator::assistant.title') }}
            </h3>
            <p>{{ $note }}</p>
        </div>

        <button
            type="button"
            class="capell-assistant-close"
            data-capell-assistant-action="close"
            title="{{ __('capell-ai-orchestrator::assistant.close') }}"
            aria-label="{{ __('capell-ai-orchestrator::assistant.close') }}"
            x-on:click="close()"
        >
            @svg('heroicon-o-x-mark', 'h-5 w-5')
        </button>
    </div>

    <div
        class="capell-assistant-talk"
        x-ref="talk"
        role="log"
        aria-live="polite"
        tabindex="0"
        aria-labelledby="capell-assistant-{{ $place }}-title"
    >
        <div
            class="capell-assistant-examples"
            x-show="turns.length === 0"
        >
            @foreach ($examples as $example)
                <button
                    type="button"
                    data-capell-assistant-action="example"
                    x-on:click="ask({{ Js::from($example) }})"
                >
                    {{ $example }}
                </button>
            @endforeach
        </div>

        <template
            x-for="turn in turns"
            x-bind:key="turn.key"
        >
            <div class="capell-assistant-turn">
                <p class="capell-assistant-question">
                    <span class="sr-only"
                        >{{ __('capell-ai-orchestrator::assistant.you') }}:</span
                    >
                    <span x-text="turn.question"></span>
                </p>

                <p
                    class="capell-assistant-status"
                    x-show="turn.status"
                >
                    @svg('heroicon-o-arrow-path', 'h-4 w-4 animate-spin')
                    <span x-text="turn.status"></span>
                </p>

                <p
                    class="capell-assistant-answer"
                    x-show="turn.answer"
                    x-text="turn.answer"
                ></p>

                <ul
                    class="capell-assistant-suggestion capell-assistant-places"
                    x-show="turn.places.length > 0"
                    aria-label="{{ __('capell-ai-orchestrator::assistant.places') }}"
                >
                    <template
                        x-for="found in turn.places"
                        x-bind:key="found.url"
                    >
                        <li>
                            <div>
                                <h4 x-text="found.title"></h4>
                                <p x-show="found.about" x-text="found.about"></p>
                            </div>
                            <a
                                data-capell-assistant-action="open-place"
                                x-bind:href="found.url"
                                x-bind:aria-label="`${words.openPlace}: ${found.title}`"
                                >{{ __('capell-ai-orchestrator::assistant.open_place') }}</a
                            >
                        </li>
                    </template>
                </ul>

                <p
                    class="capell-assistant-nothing"
                    x-show="turn.nothingFound"
                >
                    {{ __('capell-ai-orchestrator::assistant.nothing_found') }}
                </p>

                <template
                    x-for="(suggestion, index) in turn.suggestions"
                    x-bind:key="index"
                >
                    <div class="capell-assistant-suggestion">
                        <h4 x-text="suggestion.label"></h4>
                        <p x-text="suggestion.text"></p>
                        <button
                            type="button"
                            data-capell-assistant-action="copy"
                            x-on:click="copy(turn, index)"
                        >
                            @svg('heroicon-o-clipboard-document', 'h-4 w-4')
                            <span
                                x-show="turn.copied !== index"
                                >{{ __('capell-ai-orchestrator::assistant.copy') }}</span
                            >
                            <span
                                x-show="turn.copied === index"
                                >{{ __('capell-ai-orchestrator::assistant.copied') }}</span
                            >
                        </button>
                    </div>
                </template>

                <div
                    class="capell-assistant-suggestion capell-assistant-changes"
                    x-show="turn.changes.length > 0 || turn.changeProblem"
                >
                    <h4 x-show="turn.changes.length > 0">
                        {{ __('capell-ai-orchestrator::assistant.changes') }}
                    </h4>

                    <template
                        x-for="change in turn.changes"
                        x-bind:key="change.mark"
                    >
                        <div
                            class="capell-assistant-change"
                            role="group"
                            x-bind:aria-label="change.label"
                            x-bind:data-state="change.state"
                        >
                            <h5 x-text="change.label"></h5>
                            <dl>
                                <dt>
                                    {{ __('capell-ai-orchestrator::assistant.change_from') }}
                                </dt>
                                <dd x-text="change.old"></dd>
                                <dt>
                                    {{ __('capell-ai-orchestrator::assistant.change_to') }}
                                </dt>
                                <dd x-text="change.text"></dd>
                            </dl>
                            <div class="capell-assistant-decide">
                                <button
                                    type="button"
                                    class="capell-assistant-keep"
                                    data-capell-assistant-action="keep"
                                    x-show="change.state === 'open'"
                                    x-bind:disabled="saving"
                                    x-on:click="keep(turn, [change])"
                                >
                                    {{ __('capell-ai-orchestrator::assistant.keep') }}
                                </button>
                                <button
                                    type="button"
                                    data-capell-assistant-action="discard"
                                    x-show="change.state === 'open'"
                                    x-bind:disabled="saving"
                                    x-on:click="discard(change)"
                                >
                                    {{ __('capell-ai-orchestrator::assistant.discard') }}
                                </button>
                                <span x-show="change.state === 'kept'">
                                    {{ __('capell-ai-orchestrator::assistant.kept') }}
                                </span>
                                <button
                                    type="button"
                                    data-capell-assistant-action="undo"
                                    x-show="change.state === 'kept'"
                                    x-bind:disabled="saving"
                                    x-on:click="undo(turn, [change])"
                                >
                                    {{ __('capell-ai-orchestrator::assistant.undo') }}
                                </button>
                                <span x-show="change.state === 'discarded'">
                                    {{ __('capell-ai-orchestrator::assistant.not_used') }}
                                </span>
                            </div>
                        </div>
                    </template>

                    <div
                        class="capell-assistant-decide"
                        x-show="changesOf(turn, 'open').length > 1 || changesOf(turn, 'kept').length > 1"
                    >
                        <button
                            type="button"
                            class="capell-assistant-keep"
                            data-capell-assistant-action="keep-all"
                            x-show="changesOf(turn, 'open').length > 1"
                            x-bind:disabled="saving"
                            x-on:click="keep(turn, changesOf(turn, 'open'))"
                        >
                            {{ __('capell-ai-orchestrator::assistant.keep_all') }}
                        </button>
                        <button
                            type="button"
                            data-capell-assistant-action="undo-all"
                            x-show="changesOf(turn, 'kept').length > 1"
                            x-bind:disabled="saving"
                            x-on:click="undo(turn, changesOf(turn, 'kept'))"
                        >
                            {{ __('capell-ai-orchestrator::assistant.undo_all') }}
                        </button>
                    </div>

                    <p
                        x-show="turn.changeProblem"
                        x-text="turn.changeProblem"
                    ></p>
                </div>

                <div
                    class="capell-assistant-problem"
                    x-show="turn.problem"
                >
                    <p x-text="turn.problem"></p>
                    <button
                        type="button"
                        data-capell-assistant-action="try-again"
                        x-show="! pending"
                        x-on:click="tryAgain(turn)"
                    >
                        {{ __('capell-ai-orchestrator::assistant.try_again') }}
                    </button>
                </div>
            </div>
        </template>
    </div>

    <form
        class="capell-assistant-form"
        x-on:submit.prevent="ask(draft)"
    >
        <div class="capell-assistant-field">
            <textarea
                x-ref="question"
                x-model="draft"
                x-on:keydown.enter="sendOnEnter($event)"
                rows="2"
                maxlength="2000"
                placeholder="{{ $ask }}"
                aria-label="{{ $ask }}"
                aria-describedby="capell-assistant-{{ $place }}-sent"
            ></textarea>

            <button
                type="submit"
                data-capell-assistant-action="send"
                x-show="! pending"
                x-bind:disabled="draft.trim() === ''"
                title="{{ __('capell-ai-orchestrator::assistant.send') }}"
                aria-label="{{ __('capell-ai-orchestrator::assistant.send') }}"
            >
                @svg('heroicon-o-paper-airplane', 'h-5 w-5')
            </button>

            <button
                type="button"
                data-capell-assistant-action="stop"
                x-show="pending"
                x-on:click="stop()"
                title="{{ __('capell-ai-orchestrator::assistant.stop') }}"
                aria-label="{{ __('capell-ai-orchestrator::assistant.stop') }}"
            >
                @svg('heroicon-o-stop', 'h-5 w-5')
            </button>
        </div>

        <p id="capell-assistant-{{ $place }}-sent">{{ $sent }}</p>

        <button
            type="button"
            class="capell-assistant-new"
            data-capell-assistant-action="new"
            x-show="turns.length > 0 && ! pending"
            x-on:click="startAgain()"
        >
            {{ __('capell-ai-orchestrator::assistant.start_again') }}
        </button>
    </form>
</aside>
