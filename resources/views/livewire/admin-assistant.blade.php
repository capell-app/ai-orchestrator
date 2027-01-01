<div data-capell-admin-assistant>
    @if ($shown)
        @include('capell-ai-orchestrator::assistant.panel', [
            'place' => 'admin',
            'session' => $session,
            'signOutUrl' => filament()->getLogoutUrl(),
            'note' => __('capell-ai-orchestrator::assistant.note'),
            'ask' => __('capell-ai-orchestrator::assistant.ask'),
            'reading' => __('capell-ai-orchestrator::assistant.reading'),
            'sent' => $sent,
            'examples' => [
                __('capell-ai-orchestrator::assistant.example_find'),
                __('capell-ai-orchestrator::assistant.example_menu'),
                __('capell-ai-orchestrator::assistant.example_how'),
            ],
        ])
    @endif
</div>
