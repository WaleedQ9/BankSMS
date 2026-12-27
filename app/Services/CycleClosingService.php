<?php

namespace App\Services;

use App\Models\BillingCycle;
use App\Models\Budget;
use App\Models\Category;
use App\Models\CycleOverageSettlement;
use App\Models\CycleSnapshot;
use App\Models\SavingsTransfer;
use App\Models\Setting;
use App\Models\Transaction;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class CycleClosingService
{
    private const SUMMARY = '__summary__';

    private const EXPENSES = ['purchase', 'transfer', 'atm'];

    /** يؤرشف الدورة ويرحّل أرصدة البنود، كله أو لا شيء. يعيد false إن كانت مؤرشفة. */
    public function close(BillingCycle $cycle): bool
    {
        return DB::transaction(function () use ($cycle): bool {
            // Serializes two simultaneous closings of the same cycle.
            BillingCycle::whereKey($cycle->id)->lockForUpdate()->first();
            if (CycleSnapshot::where('cycle_id', $cycle->id)->exists()) {
                return false;
            }

            $budgets = Budget::with('category')->get()->filter(fn (Budget $budget) => $budget->category);
            $spent = $this->spentByCategory($cycle);
            foreach ($budgets as $budget) {
                $this->createRow(
                    $cycle,
                    $budget->category,
                    (float) $budget->monthly_amount + (float) $budget->category->carried_balance,
                    (float) ($spent[$budget->category_id] ?? 0)
                );
            }
            CycleSnapshot::create([
                'cycle_id' => $cycle->id,
                'category_name' => self::SUMMARY,
                'category_icon' => '',
                'category_color' => '',
                'budget_amount' => $budgets->sum('monthly_amount'),
                'remaining_amount' => 0,
                ...$this->totals($cycle),
            ]);

            $result = $this->settle($cycle);
            foreach ($result['carried'] as $categoryId => $amount) {
                Category::whereKey($categoryId)->update(['carried_balance' => $amount]);
            }
            if ($result['savings'] > 0) {
                Category::whereKey($result['savings_category_id'])->increment('carried_balance', $result['savings']);
            }
            $this->recordSettlement($cycle, $result);

            return true;
        });
    }

    /**
     * يعيد مطابقة أرشيف دورة مغلقة بعد تغيّر عملياتها، ويصحح الأرصدة المرحّلة بالفرق فقط
     * حتى لا تضيع أي «إضافة لمرة واحدة» تمت بعد الإغلاق.
     */
    public function refresh(BillingCycle $cycle): void
    {
        if ($cycle->is_open) {
            return;
        }

        DB::transaction(function () use ($cycle): void {
            $rows = CycleSnapshot::where('cycle_id', $cycle->id)->lockForUpdate()->get();
            if ($rows->isEmpty()) {
                return;
            }

            $before = $this->settle($cycle);
            $spent = $this->spentByCategory($cycle);

            foreach ($rows->whereNotNull('category_id') as $row) {
                $amount = (float) ($spent[$row->category_id] ?? 0);
                $row->update([
                    'spent_amount' => $amount,
                    'remaining_amount' => (float) $row->budget_amount - $amount,
                ]);
            }
            // Categories created after the closing had no budget in that cycle.
            foreach (Category::findMany($spent->keys()->diff($rows->pluck('category_id'))) as $category) {
                $this->createRow($cycle, $category, 0, (float) $spent[$category->id]);
            }
            $rows->firstWhere('category_name', self::SUMMARY)?->update($this->totals($cycle));

            // ponytail: only the latest closed cycle feeds today's balances directly. Older cycles
            // get a corrected archive only; replay every later closing if that ever matters.
            if (BillingCycle::where('is_open', false)->where('start_date', '>', $cycle->start_date)->exists()) {
                return;
            }

            $after = $this->settle($cycle);
            $deltas = [];
            foreach ($after['carried'] as $categoryId => $amount) {
                $deltas[$categoryId] = $amount - ($before['carried'][$categoryId] ?? 0);
            }
            if ($savingsId = $after['savings_category_id']) {
                $deltas[$savingsId] = ($deltas[$savingsId] ?? 0) + $after['savings'] - $before['savings'];
            }
            foreach ($deltas as $categoryId => $delta) {
                if (abs($delta) >= 0.005) {
                    $category = Category::findOrFail($categoryId);
                    $category->update(['carried_balance' => max(0, round((float) $category->carried_balance + $delta, 2))]);
                }
            }
            $this->recordSettlement($cycle, $after);
        });
    }

    /** نتيجة الإغلاق محسوبة من الأرشيف: المرحّل لكل بند، والمحوّل للادخار، وتغطية العجز. */
    public function settle(BillingCycle $cycle): array
    {
        $rows = CycleSnapshot::with('category')
            ->where('cycle_id', $cycle->id)
            ->where('category_name', '!=', self::SUMMARY)
            ->get();
        $sourceId = Setting::getValue('auto_settle_overages', '0') === '1'
            ? (int) Setting::getValue('overage_source_category_id', '0')
            : 0;
        $savingsCategory = Category::find(Setting::getValue('savings_category_id'));
        $source = $sourceId ? $rows->firstWhere('category_id', $sourceId) : null;

        $deficits = $source ? $rows
            ->filter(fn (CycleSnapshot $row) => $row->category_id !== $sourceId && (float) $row->remaining_amount < 0)
            ->map(fn (CycleSnapshot $row) => [
                'category_id' => $row->category_id,
                'name' => $row->category_name,
                'icon' => $row->category_icon,
                'amount' => -(float) $row->remaining_amount,
            ])->values() : collect();
        $totalDeficit = round((float) $deficits->sum('amount'), 2);
        $coverage = $source ? min($totalDeficit, max(0, (float) $source->remaining_amount)) : 0;

        $carried = [];
        $savings = 0;
        foreach ($rows as $row) {
            if (! $row->category?->is_active) {
                continue;
            }
            $remaining = (float) $row->remaining_amount - ($row->category_id === $sourceId ? $coverage : 0);
            $remaining = max(0, round($remaining, 2));
            $isSavings = $row->category->rollover_type === 'savings';
            $carried[$row->category_id] = $isSavings ? 0 : $remaining;
            $savings += $isSavings ? $remaining : 0;
        }

        return [
            'carried' => $carried,
            'savings' => $savingsCategory ? round($savings, 2) : 0,
            'savings_category_id' => $savingsCategory?->id,
            'source_category_id' => $source?->category_id,
            'deficits' => $deficits->all(),
            'total_deficit' => $totalDeficit,
            'coverage' => $coverage,
        ];
    }

    private function recordSettlement(BillingCycle $cycle, array $result): void
    {
        SavingsTransfer::firstOrNew(['cycle_id' => $cycle->id], ['created_at' => now()])
            ->fill(['amount' => $result['savings']])->save();

        if ($result['total_deficit'] <= 0) {
            CycleOverageSettlement::where('cycle_id', $cycle->id)->delete();

            return;
        }

        CycleOverageSettlement::firstOrNew(['cycle_id' => $cycle->id], ['created_at' => now()])->fill([
            'source_category_id' => $result['source_category_id'],
            'total_deficit' => $result['total_deficit'],
            'covered_amount' => $result['coverage'],
            'uncovered_amount' => round($result['total_deficit'] - $result['coverage'], 2),
            'details' => $result['deficits'],
        ])->save();
    }

    private function createRow(BillingCycle $cycle, Category $category, float $budget, float $spent): void
    {
        CycleSnapshot::create([
            'cycle_id' => $cycle->id,
            'category_id' => $category->id,
            'category_name' => $category->name,
            'category_icon' => $category->icon,
            'category_color' => $category->color,
            'budget_amount' => $budget,
            'spent_amount' => $spent,
            'remaining_amount' => $budget - $spent,
            'income_total' => 0,
            'transaction_count' => 0,
        ]);
    }

    private function spentByCategory(BillingCycle $cycle): Collection
    {
        return Transaction::where('cycle_id', $cycle->id)
            ->where('is_classified', true)
            ->whereNotNull('category_id')
            ->groupBy('category_id')
            ->selectRaw('category_id, SUM(amount) as total')
            ->pluck('total', 'category_id');
    }

    private function totals(BillingCycle $cycle): array
    {
        $expenses = Transaction::where('cycle_id', $cycle->id)->whereIn('type', self::EXPENSES);

        return [
            'spent_amount' => (clone $expenses)->sum('amount'),
            'transaction_count' => $expenses->count(),
            'income_total' => Transaction::where('cycle_id', $cycle->id)->where('type', 'income')->sum('amount'),
        ];
    }
}
