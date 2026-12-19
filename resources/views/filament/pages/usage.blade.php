@php($report = $this->report())

<x-filament-panels::page>
    <x-filament::section
        :heading="__('capell-ai-orchestrator::spend-caps.usage_month_heading')"
    >
        <p class="text-2xl font-semibold">
            {{ number_format($report->total, 2) }} {{ $this->currency() }}
        </p>
        <p class="text-sm text-gray-500 dark:text-gray-400">
            @if ($this->budget() > 0)
                {{ __('capell-ai-orchestrator::spend-caps.usage_of_budget', ['budget' => number_format($this->budget(), 2), 'currency' => $this->currency()]) }}
            @else
                {{ __('capell-ai-orchestrator::spend-caps.usage_no_budget') }}
            @endif
        </p>
        <p class="mt-2 text-xs text-gray-500 dark:text-gray-400">
            {{ __('capell-ai-orchestrator::spend-caps.usage_estimate_note') }}
        </p>
    </x-filament::section>

    @foreach ($this->tables() as $headingKey => $rows)
        <x-filament::section
            :heading="__('capell-ai-orchestrator::spend-caps.' . $headingKey)"
        >
            <table
                class="w-full divide-y divide-gray-200 text-sm dark:divide-white/10"
            >
                <tbody class="divide-y divide-gray-100 dark:divide-white/10">
                    @forelse ($rows as $row)
                        <tr>
                            <td class="px-3 py-2">{{ $row['label'] }}</td>
                            <td class="px-3 py-2 text-right tabular-nums">
                                {{ number_format($row['amount'], 2) }} {{ $this->currency() }}
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td class="px-3 py-2 text-gray-500">
                                {{ __('capell-ai-orchestrator::spend-caps.usage_empty') }}
                            </td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </x-filament::section>
    @endforeach
</x-filament-panels::page>
