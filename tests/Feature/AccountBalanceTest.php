<?php

use App\Models\Budget;
use App\Models\Category;
use App\Models\Transaction;
use App\Services\BillingCycleService;
use App\Services\BudgetService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;

uses(RefreshDatabase::class);

beforeEach(function () {
    Http::preventStrayRequests();
    Carbon::setTestNow('2026-12-27 12:00');
    $this->withSession(['otp_verified' => true, 'otp_expires_at' => now()->addDay()]);
});

function recordTransaction($cycle, string $type, float $amount, ?int $categoryId = null): Transaction
{
    return Transaction::create([
        'cycle_id' => $cycle->id,
        'week_id' => $cycle->weeks()->first()->id,
        'category_id' => $categoryId,
        'type' => $type,
        'amount' => $amount,
        'transaction_date' => $cycle->start_date->copy()->addDay(),
        'sms_raw' => 'test',
        'is_classified' => $type === 'income' || $categoryId !== null,
    ]);
}

test('closing a cycle keeps income that was never allocated to a budget', function () {
    $category = Category::create(['name' => 'مطاعم', 'icon' => 'x', 'color' => '#000000']);
    Budget::create(['category_id' => $category->id, 'monthly_amount' => 1000]);

    $service = app(BillingCycleService::class);
    $cycle = $service->startCycleOnSalary(Carbon::parse('2026-11-26'));
    recordTransaction($cycle, 'income', 2303);
    recordTransaction($cycle, 'purchase', 400, $category->id);
    expect(Transaction::accountBalance())->toBe(1903.0);

    $service->startCycleOnSalary(Carbon::parse('2026-12-27'));

    expect(Transaction::accountBalance())->toBe(1903.0)
        ->and((float) $category->fresh()->carried_balance)->toBe(600.0);

    foreach (['dashboard', 'summary.index'] as $page) {
        $this->get(route($page))->assertOk()
            ->assertViewHas('expectedAccountBalance', 1903.0)
            ->assertViewHas('previousBalance', 1903.0);
    }
});

test('reconciling matches the bank without adding a transaction', function () {
    $cycle = app(BillingCycleService::class)->startCycleOnSalary(Carbon::parse('2026-12-27'));
    recordTransaction($cycle, 'income', 1000);

    $this->post(route('settings.updateBalance'), ['actual_balance' => '945.25'])->assertSessionHasNoErrors();
    expect(Transaction::accountBalance())->toBe(945.25)->and(Transaction::count())->toBe(1);

    $expense = recordTransaction($cycle, 'atm', 45.25);
    expect(Transaction::accountBalance())->toBe(900.0);
    $expense->delete();
    expect(Transaction::accountBalance())->toBe(945.25);

    // Reconciling again replaces the difference instead of stacking it.
    $this->post(route('settings.updateBalance'), ['actual_balance' => '945.25']);
    expect(Transaction::accountBalance())->toBe(945.25);

    $this->post(route('settings.updateBalance'), ['actual_balance' => 'abc'])->assertSessionHasErrors('actual_balance');
    $this->get(route('settings.index'))->assertOk()->assertSee('945.25');
});

test('a one-time top-up uses unallocated money and never changes the fixed budget', function () {
    $category = Category::create(['name' => 'صحة', 'icon' => 'x', 'color' => '#000000', 'carried_balance' => 8]);
    $budget = Budget::create(['category_id' => $category->id, 'monthly_amount' => 300]);
    $cycle = app(BillingCycleService::class)->startCycleOnSalary(Carbon::parse('2026-12-27'));
    recordTransaction($cycle, 'income', 1608.89);

    $unallocated = fn () => app(BudgetService::class)->getUnallocatedBalance($cycle);
    $topUp = fn ($amount) => $this->post(route('categories.topUp', $category), ['top_up_amount' => $amount]);
    expect($unallocated())->toBe(1300.89);

    $topUp('500')->assertSessionHasNoErrors();
    expect($unallocated())->toBe(800.89)
        ->and((float) $category->fresh()->carried_balance)->toBe(508.0)
        ->and((float) $budget->fresh()->monthly_amount)->toBe(300.0)
        ->and(Transaction::accountBalance())->toBe(1608.89);

    foreach (['800.90', '-508.01', '0', '0.00', '1.234', 'abc'] as $invalid) {
        $topUp($invalid)->assertSessionHasErrors('top_up_amount');
    }

    $topUp('-500')->assertSessionHasNoErrors();
    expect($unallocated())->toBe(1300.89);

    // Overspending a category is paid from the unallocated money.
    recordTransaction($cycle, 'purchase', 408, $category->id);
    expect($unallocated())->toBe(1200.89);
    $this->get(route('categories.index'))->assertOk()->assertViewHas('unallocatedBalance', 1200.89);
    $this->get(route('summary.index'))->assertOk()->assertViewHas('availableAfterBudgets', fn ($value) => round($value, 2) === 1200.89);
});
