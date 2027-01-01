{{-- Opens the assistant from the admin's top bar. A dot says that an answer came while the panel was closed. --}}
<button
    type="button"
    class="capell-assistant-button"
    data-capell-assistant-button="admin"
    title="{{ __('capell-ai-orchestrator::assistant.open') }}"
    aria-label="{{ __('capell-ai-orchestrator::assistant.open') }}"
    aria-controls="capell-assistant-admin"
    aria-expanded="false"
    x-data="{ state: window.capellAssistantStates?.admin ?? { open: false, unread: false } }"
    x-on:capell-ai-assistant-state.window="
        if ($event.detail.place === 'admin') state = $event.detail
    "
    x-on:click="$dispatch('capell-ai-assistant-toggle', { place: 'admin' })"
    x-bind:aria-expanded="state.open ? 'true' : 'false'"
>
    @svg('heroicon-o-sparkles', 'h-5 w-5')
    <span
        class="capell-assistant-button-label"
        >{{ __('capell-ai-orchestrator::assistant.open') }}</span
    >
    <span
        class="capell-assistant-dot"
        role="status"
        x-show="state.unread"
        x-cloak
    >
        <span
            class="sr-only"
            >{{ __('capell-ai-orchestrator::assistant.unread') }}</span
        >
    </span>
</button>
