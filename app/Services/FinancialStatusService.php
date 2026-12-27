<?php

namespace App\Services;

use App\Models\BillingCycle;
use App\Models\Budget;
use App\Models\CycleSnapshot;
use App\Models\Setting;
use App\Models\Transaction;

/** حالة الدورة الحالية بأرقام محسوبة وتنبيهات مرتبة، لملخص تيليجرام ونصيحة الذكاء الاصطناعي. */
class FinancialStatusService
{
    private const NEAR_LIMIT = 85;

    public function __construct(
        private BillingCycleService $cycleService,
        private BudgetService $budgetService,
    ) {}

    public function current(): array
    {
        $cycle = $this->cycleService->getCurrentCycle();
        $week = $this->cycleService->getCurrentWeek();
        $today = now()->startOfDay();
        $daysLeftInWeek = max(0, (int) $today->diffInDays($week->end_date, false));
        $salaryDate = $this->cycleService->getExpectedSalaryDate($cycle);
        $daysToSalary = max(0, (int) $today->diffInDays($salaryDate, false));
        $savingsId = (int) Setting::getValue('savings_category_id', '0');
        $usual = $this->usualSpending();

        $items = [];
        foreach (Budget::with('category')->get()->sortBy('category.sort_order') as $budget) {
            $category = $budget->category;
            $spent = $this->budgetService->getCycleSpent($category->id, $cycle->id);
            $limit = (float) $budget->monthly_amount + (float) $category->carried_balance;
            if ($limit <= 0 && $spent <= 0) {
                continue;
            }

            $weekly = null;
            if ($category->show_in_weekly) {
                $allowance = $this->budgetService->getWeeklyAllowance($category->id, $cycle, $week);
                if ($allowance > 0) {
                    $weekSpent = $this->budgetService->getWeeklySpent($category->id, $week->id);
                    $weekly = ['spent' => $weekSpent, 'limit' => $allowance, 'percent' => (int) round($weekSpent / $allowance * 100)];
                }
            }

            $item = [
                'name' => $category->name,
                'icon' => $category->icon,
                'spent' => $spent,
                'limit' => $limit,
                'remaining' => round($limit - $spent, 2),
                'percent' => $limit > 0 ? (int) round($spent / $limit * 100) : 100,
                'usual' => $usual[$category->id] ?? null,
                'in_plan' => (bool) $category->show_in_weekly,
                'is_savings' => $category->id === $savingsId,
                'weekly' => $weekly,
            ];
            $items[] = [...$item, 'alert' => $this->alert($item, $daysLeftInWeek)];
        }

        $items = collect($items);
        $balance = Transaction::accountBalance();
        $unallocated = $this->budgetService->getUnallocatedBalance($cycle);
        $plan = $items->where('in_plan', true)->where('is_savings', false);
        $expenses = Transaction::where('cycle_id', $cycle->id)->whereIn('type', ['purchase', 'transfer', 'atm']);
        $unclassified = (clone $expenses)->where('is_classified', false);

        return [
            'week' => $week->week_number,
            'total_weeks' => $cycle->weeks()->count(),
            'days_left_in_week' => $daysLeftInWeek,
            'salary_date' => $salaryDate,
            'days_to_salary' => $daysToSalary,
            'items' => $items,
            'alerts' => $items->whereNotNull('alert')
                ->sortBy([['alert.priority', 'asc'], ['alert.amount', 'desc']])->values(),
            'spent' => (float) $items->sum('spent'),
            'limit' => (float) $items->sum('limit'),
            'balance' => $balance,
            'unallocated' => $unallocated,
            // What the spending plan still allows, less any shortfall in the account.
            'daily_allowance' => $plan->isEmpty() ? null : max(
                0,
                $plan->sum(fn ($item) => max(0, $item['remaining'])) + min(0, $unallocated)
            ) / max(1, $daysToSalary),
            'unclassified_count' => $unclassified->count(),
            'unclassified_amount' => (float) $unclassified->sum('amount'),
        ];
    }

    /** أهم تنبيه للبند: تجاوز الميزانية، ثم تجاوز حصة الفترة، ثم الاقتراب من الحد. بلوغ 100% ليس تنبيهاً. */
    private function alert(array $item, int $daysLeftInWeek): ?array
    {
        if ($item['is_savings']) {
            return null;
        }

        $weekly = $item['weekly'];
        // 99.9% is a paid bill, not a warning, so the rounded percentage decides.
        $isNear = fn (array $row) => $row['limit'] > 0 && $row['percent'] >= self::NEAR_LIMIT && $row['percent'] < 100;

        return match (true) {
            $item['remaining'] < 0 => ['priority' => 1, 'type' => 'تجاوز الميزانية', 'amount' => -$item['remaining']],
            $weekly && round($weekly['spent'] - $weekly['limit'], 2) > 0 => ['priority' => 2, 'type' => 'تجاوز حصة الفترة', 'amount' => $weekly['spent'] - $weekly['limit']],
            $isNear($item) => ['priority' => 3, 'type' => 'قريب من الحد', 'amount' => $item['remaining']],
            $weekly && $daysLeftInWeek > 0 && $isNear($weekly) => ['priority' => 3, 'type' => 'قريب من حصة الفترة', 'amount' => $weekly['limit'] - $weekly['spent']],
            default => null,
        };
    }

    /** @return array<int, float> متوسط صرف كل بند في آخر 3 دورات مغلقة */
    private function usualSpending(): array
    {
        $cycleIds = BillingCycle::where('is_open', false)->latest('start_date')->limit(3)->pluck('id');

        return CycleSnapshot::whereIn('cycle_id', $cycleIds)->whereNotNull('category_id')->get()
            ->groupBy('category_id')
            // One earlier cycle is not a habit.
            ->filter(fn ($rows) => $rows->count() >= 2)
            ->map(fn ($rows) => (float) $rows->avg('spent_amount'))
            ->all();
    }
}
