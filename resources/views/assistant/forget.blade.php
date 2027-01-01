{{-- Nobody is signed in here any more, so what was said to the assistant in this tab goes. --}}
<script
    src="{{ \Filament\Support\Facades\FilamentAsset::getScriptSrc('assistant-forget', 'capell-app/ai-orchestrator') }}"
    @if (filled($cspNonce = \Illuminate\Support\Facades\Vite::cspNonce())) nonce="{{ $cspNonce }}" @endif
></script>
