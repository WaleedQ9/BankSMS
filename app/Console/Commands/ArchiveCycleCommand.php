<?php

namespace App\Console\Commands;

use App\Models\BillingCycle;
use App\Models\CycleSnapshot;
use App\Services\BudgetRecommendationService;
use App\Services\CycleClosingService;
use App\Services\TelegramService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class ArchiveCycleCommand extends Command
{
    protected $signature = 'cycle:archive {--cycle= : Cycle ID to archive (defaults to every ended cycle)}';
    protected $description = 'Archive a billing cycle snapshot';

    public function handle(CycleClosingService $closing): int
    {
        $cycles = $this->option('cycle')
            ? collect([BillingCycle::findOrFail($this->option('cycle'))])
            : BillingCycle::where('end_date', '<', now()->toDateString())
                ->whereNotIn('id', CycleSnapshot::select('cycle_id')->distinct())
                ->get();

        foreach ($cycles as $cycle) {
            if (!$closing->close($cycle)) {
                $this->warn("Cycle {$cycle->id} already archived.");
                continue;
            }

            // Network calls wait for the outermost commit and can never undo or block the closing.
            DB::afterCommit(function () use ($cycle): void {
                try {
                    if (app(BudgetRecommendationService::class)->generateFor($cycle)) {
                        app(TelegramService::class)->sendMessage('✨ اقتراح ميزانية الدورة القادمة جاهز. افتح التطبيق لمراجعته وتطبيقه عند رغبتك.');
                    }
                } catch (\Throwable $exception) {
                    report($exception);
                }
            });
            $this->info("Cycle {$cycle->id} archived successfully.");
        }

        return 0;
    }
}
