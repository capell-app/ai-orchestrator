<?php

declare(strict_types=1);

namespace Capell\AiSpendCaps\Actions;

use Capell\AIOrchestrator\Models\AIGenerationHistory;
use Capell\AiSpendCaps\Data\SpendReportData;
use Capell\AiSpendCaps\Support\ModelPrices;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;

/**
 * Adds up the estimated spend recorded in the AI generation history for a period.
 * The history stores tokens and the model, so the cost is estimated from the price list.
 */
class BuildSpendReportAction
{
    use AsFake;
    use AsObject;

    public function handle(CarbonImmutable $from, CarbonImmutable $to, int|string|null $userId = null): SpendReportData
    {
        $prices = ModelPrices::fromConfig();

        $rows = AIGenerationHistory::query()
            ->where('created_at', '>=', $from)
            ->where('created_at', '<', $to)
            ->when($userId !== null, fn ($query) => $query->where('created_by_user_id', $userId))
            ->groupBy('model', 'action', 'created_by_user_id', 'site_id')
            ->select([
                'model',
                'action',
                'created_by_user_id',
                'site_id',
                DB::raw('SUM(prompt_tokens) as prompt_tokens'),
                DB::raw('SUM(completion_tokens) as completion_tokens'),
                DB::raw('SUM(total_tokens) as total_tokens'),
            ])
            ->toBase()
            ->get();

        $total = 0.0;
        $byCapability = [];
        $byUser = [];
        $bySite = [];

        foreach ($rows as $row) {
            $spend = $prices->estimate(
                is_string($row->model) ? $row->model : null,
                (int) $row->prompt_tokens,
                (int) $row->completion_tokens,
                (int) ($row->total_tokens ?? 0),
            );
            $capability = is_string($row->action) ? $row->action : 'unknown';
            $user = $row->created_by_user_id === null ? 'system' : (string) $row->created_by_user_id;
            $site = $row->site_id === null ? 'none' : (string) $row->site_id;

            $total += $spend;
            $byCapability[$capability] = ($byCapability[$capability] ?? 0.0) + $spend;
            $byUser[$user] = ($byUser[$user] ?? 0.0) + $spend;
            $bySite[$site] = ($bySite[$site] ?? 0.0) + $spend;
        }

        arsort($byCapability);
        arsort($byUser);
        arsort($bySite);

        return new SpendReportData($from, $to, $total, $byCapability, $byUser, $bySite);
    }
}
