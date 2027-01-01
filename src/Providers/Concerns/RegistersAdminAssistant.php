<?php

declare(strict_types=1);

namespace Capell\AIOrchestrator\Providers\Concerns;

use Capell\AIOrchestrator\Livewire\AdminAssistant;
use Capell\AIOrchestrator\Support\Assistant\AdminAssistantAccess;
use Filament\Facades\Filament;
use Filament\Support\Assets\Css;
use Filament\Support\Assets\Js;
use Filament\Support\Facades\FilamentAsset;
use Filament\Support\Facades\FilamentView;
use Filament\View\PanelsRenderHook;
use Illuminate\Contracts\View\View;
use Livewire\Livewire;

/** The assistant on every screen of Capell's admin: its button in the top bar, and its panel at the end of the page. */
trait RegistersAdminAssistant
{
    protected function bootAdminAssistant(): void
    {
        Livewire::component('capell-ai-orchestrator.admin-assistant', AdminAssistant::class);
        FilamentAsset::register([
            Css::make('ai-orchestrator', __DIR__ . '/../../../resources/css/ai-orchestrator.css'),
            Js::make('assistant', __DIR__ . '/../../../resources/js/assistant.js')->loadedOnRequest(),
            Js::make('assistant-forget', __DIR__ . '/../../../resources/js/assistant-forget.js')->loadedOnRequest(),
        ], package: self::$packageName);

        FilamentView::registerRenderHook(
            PanelsRenderHook::GLOBAL_SEARCH_AFTER,
            static fn (): ?View => AdminAssistantAccess::shown() ? view('capell-ai-orchestrator::assistant.button') : null,
        );
        FilamentView::registerRenderHook(
            PanelsRenderHook::BODY_END,
            static fn (): ?View => match (true) {
                ! AdminAssistantAccess::isCapellPanel() => null,
                Filament::auth()->guest() => view('capell-ai-orchestrator::assistant.forget'),
                AdminAssistantAccess::shown() => view('capell-ai-orchestrator::assistant.mount'),
                default => null,
            },
        );
    }
}
