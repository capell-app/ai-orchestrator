{{-- A file, because a site can allow no script that stands in the page itself. --}}
<script
    src="{{ \Filament\Support\Facades\FilamentAsset::getScriptSrc('assistant', 'capell-app/ai-orchestrator') }}"
    @if (filled($cspNonce = \Illuminate\Support\Facades\Vite::cspNonce())) nonce="{{ $cspNonce }}" @endif
    data-navigate-once
></script>
