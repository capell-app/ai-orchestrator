@php
    use Capell\AIOrchestrator\Enums\AiService;

    $chosen = $this->chosen();
    $isKnownKey = $this->hasKeyFor($chosen);
@endphp

<x-filament-panels::page>
    @if ($this->isConnected())
        <p
            class="capell-ai-connect-state"
            data-capell-ai-connected
        >
            @svg('heroicon-o-check-circle')
            {{ __('capell-ai-orchestrator::connect.connected', ['service' => $this->connectedService()]) }}
        </p>
    @endif

    @if ($this->hasNoQueue())
        <p
            class="capell-ai-result"
            data-state="not-asked"
            data-capell-ai-no-queue
        >
            @svg('heroicon-o-exclamation-triangle')
            {{ __('capell-ai-orchestrator::connect.no_queue', ['command' => \Capell\AIOrchestrator\Support\Ai\AiQueue::workerCommand()]) }}
        </p>
    @endif

    <x-filament::section
        :heading="__('capell-ai-orchestrator::connect.heading')"
    >
        {{-- The key is read from its field when a button is pressed. It is never part of this page's state. --}}
        <form
            class="capell-ai-connect"
            x-data="{
                typed: false,
                key() {
                    this.typed = false

                    return this.$refs.key?.value ?? ''
                },
                save(switchOn) {
                    this.$wire.save(this.key(), switchOn)
                },
                refused() {
                    return this.$wire.result?.refused === true && ! this.typed
                },
            }"
            x-on:submit.prevent="save(! refused())"
        >
            <fieldset class="capell-ai-services">
                <legend class="sr-only">
                    {{ __('capell-ai-orchestrator::connect.service') }}
                </legend>
                @foreach (AiService::cases() as $service)
                    <label>
                        <input
                            type="radio"
                            name="service"
                            value="{{ $service->value }}"
                            wire:model.live="service"
                        />
                        <strong>{{ $service->label() }}</strong>
                        <span
                            >{{ $service->needsKey() ? $service->maker() : __('capell-ai-orchestrator::connect.own_server') }}</span
                        >
                    </label>
                @endforeach
            </fieldset>

            <div class="capell-ai-field">
                @if ($chosen->needsKey())
                    <label for="capell-ai-key">
                        {{ __('capell-ai-orchestrator::connect.key', ['maker' => $chosen->maker()]) }}
                    </label>
                @endif
                <div class="capell-ai-key">
                    @if ($chosen->needsKey())
                        <input
                            id="capell-ai-key"
                            type="password"
                            x-ref="key"
                            x-on:input="typed = true"
                            wire:ignore
                            wire:key="capell-ai-key-{{ $chosen->value }}"
                            autocomplete="off"
                            spellcheck="false"
                            data-1p-ignore
                            placeholder="{{ $isKnownKey ? __('capell-ai-orchestrator::connect.key_saved') : '' }}"
                            aria-describedby="capell-ai-key-help"
                        />
                    @endif
                    <x-filament::button
                        color="gray"
                        x-on:click="$wire.test(key())"
                        wire:target="test"
                        data-capell-ai-action="test"
                    >
                        {{ __('capell-ai-orchestrator::connect.test') }}
                    </x-filament::button>
                </div>
                @error('key')
                    <p
                        class="capell-ai-error"
                        role="alert"
                    >
                        {{ $message }}
                    </p>
                @enderror
                <p id="capell-ai-key-help">
                    @if ($chosen->needsKey())
                        {{ __('capell-ai-orchestrator::connect.key_bill_' . $chosen->value) }}
                        {{ __('capell-ai-orchestrator::connect.key_from') }}
                        <a
                            href="{{ $chosen->keyUrl() }}"
                            target="_blank"
                            rel="noopener noreferrer"
                            >{{ $chosen->keyPlace() }}</a
                        >
                    @else
                        {{ __('capell-ai-orchestrator::connect.own_server_help') }}
                    @endif
                </p>
            </div>

            <div
                role="status"
                aria-live="polite"
            >
                <p
                    class="capell-ai-testing"
                    wire:loading.flex
                    wire:target="test, save"
                >
                    @svg('heroicon-o-arrow-path', 'animate-spin')
                    {{ __('capell-ai-orchestrator::connect.testing', ['service' => $chosen->label()]) }}
                </p>
                @if ($result !== null)
                    <p
                        class="capell-ai-result"
                        data-state="{{ $result['answered'] ? 'answered' : ($result['refused'] ? 'refused' : 'not-asked') }}"
                        wire:loading.remove
                        wire:target="test, save"
                    >
                        @svg($result['answered'] ? 'heroicon-o-check' : ($result['refused'] ? 'heroicon-o-x-mark' : 'heroicon-o-clock'))
                        {{ $result['message'] }}
                    </p>
                @endif
            </div>

            <div class="capell-ai-field">
                <label for="capell-ai-model">
                    {{ __('capell-ai-orchestrator::connect.model') }}
                </label>
                <select
                    id="capell-ai-model"
                    wire:model.live="model"
                    wire:key="capell-ai-model-{{ $chosen->value }}"
                >
                    @foreach ($this->modelOptions() as $value => $label)
                        <option value="{{ $value }}">{{ $label }}</option>
                    @endforeach
                </select>
                @if ($model === self::OTHER_MODEL)
                    <label for="capell-ai-other-model">
                        {{ __('capell-ai-orchestrator::connect.other_model') }}
                    </label>
                    <input
                        id="capell-ai-other-model"
                        type="text"
                        wire:model.blur="otherModel"
                        maxlength="100"
                        autocomplete="off"
                        spellcheck="false"
                    />
                @endif
                @foreach (['model', 'otherModel'] as $field)
                    @error($field)
                        <p
                            class="capell-ai-error"
                            role="alert"
                        >
                            {{ $message }}
                        </p>
                    @enderror
                @endforeach
            </div>

            @if ($chosen->needsKey())
                <div class="capell-ai-field capell-ai-limit">
                    <label for="capell-ai-monthly-limit">
                        {{ __('capell-ai-orchestrator::connect.monthly_limit', ['currency' => $this->currency()]) }}
                    </label>
                    <input
                        id="capell-ai-monthly-limit"
                        type="number"
                        min="0"
                        step="any"
                        inputmode="decimal"
                        wire:model="monthlyLimit"
                        aria-describedby="capell-ai-limit-help"
                    />
                    @error('monthlyLimit')
                        <p
                            class="capell-ai-error"
                            role="alert"
                        >
                            {{ $message }}
                        </p>
                    @enderror
                    <p id="capell-ai-limit-help">
                        {{ __('capell-ai-orchestrator::connect.' . ($this->stopsAtLimit() ? 'monthly_limit_stops' : 'monthly_limit_warns')) }}
                    </p>
                </div>
            @endif

            <div class="capell-ai-buttons">
                <x-filament::button
                    type="submit"
                    wire:target="save"
                    x-show="! refused()"
                    data-capell-ai-action="save"
                >
                    {{ __('capell-ai-orchestrator::connect.save_on') }}
                </x-filament::button>
                <x-filament::button
                    type="submit"
                    color="gray"
                    wire:target="save"
                    x-show="refused()"
                    x-cloak
                    data-capell-ai-action="save-off"
                >
                    {{ __('capell-ai-orchestrator::connect.save_off') }}
                </x-filament::button>
                @if ($this->isConnected())
                    <x-filament::button
                        color="gray"
                        wire:click="switchOff"
                        wire:target="switchOff"
                        data-capell-ai-action="switch-off"
                    >
                        {{ __('capell-ai-orchestrator::connect.switch_off') }}
                    </x-filament::button>
                @endif
            </div>
        </form>
    </x-filament::section>

    <p class="capell-ai-more">
        <a
            href="{{ $this->moreSettingsUrl() }}"
            >{{ __('capell-ai-orchestrator::connect.more_settings') }}</a
        >
    </p>
</x-filament-panels::page>
