<?php

use App\Models\BillingCycle;
use App\Models\Budget;
use App\Models\Category;
use App\Models\CycleOverageSettlement;
use App\Models\CycleSnapshot;
use App\Models\PendingSalaryConfirmation;
use App\Models\SavingsTransfer;
use App\Models\Setting;
use App\Models\Transaction;
use App\Services\BillingCycleService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;

uses(RefreshDatabase::class);

beforeEach(function () {
    Http::preventStrayRequests();
    Http::fake(['api.telegram.org/*' => Http::response(['ok' => true])]);
    Setting::setValue('telegram_bot_token', 'test');
    Setting::setValue('telegram_chat_id', '1');
    Carbon::setTestNow('2026-12-23 20:00');
    $this->withSession(['otp_verified' => true, 'otp_expires_at' => now()->addYear()]);
    $this->service = app(BillingCycleService::class);
    $this->cycle = $this->service->startCycleOnSalary(Carbon::parse('2026-11-27 08:00'));
});

function category(string $name, float $budget, string $rollover = 'rollover'): Category
{
    $category = Category::create(['name' => $name, 'icon' => 'x', 'color' => '#000000', 'rollover_type' => $rollover]);
    Budget::create(['category_id' => $category->id, 'monthly_amount' => $budget]);

    return $category;
}

function spend(BillingCycle $cycle, string $date, float $amount, ?Category $category = null): Transaction
{
    $date = Carbon::parse($date);

    return Transaction::create([
        'cycle_id' => $cycle->id,
        'week_id' => app(BillingCycleService::class)->getWeekForDate($cycle, $date)->id,
        'category_id' => $category?->id,
        'type' => 'purchase',
        'amount' => $amount,
        'transaction_date' => $date,
        'sms_raw' => 'test',
        'is_classified' => $category !== null,
    ]);
}

function pendingSalary(string $date): PendingSalaryConfirmation
{
    return PendingSalaryConfirmation::create([
        'sms_hash' => $date, 'amount' => 5000, 'transaction_date' => $date, 'sms_raw' => 'salary',
    ])->fresh();
}

function carried(Category $category): float
{
    return (float) $category->fresh()->carried_balance;
}

test('confirming a late salary keeps every transaction and moves later spending', function () {
    $food = category('food', 1000);
    $before = spend($this->cycle, '2026-12-07 10:00', 100, $food);
    $sameDay = spend($this->cycle, '2026-12-15 07:00', 50, $food);
    $after = [spend($this->cycle, '2026-12-15 09:00', 10, $food), spend($this->cycle, '2026-12-21 10:00', 20, $food), spend($this->cycle, '2026-12-22 10:00', 30, $food)];

    $this->post(route('salary-confirmations.resolve', pendingSalary('2026-12-15 08:00')), ['decision' => 'start_cycle'])->assertRedirect();

    $new = BillingCycle::where('is_open', true)->sole();
    expect(Transaction::count())->toBe(6)
        ->and($before->fresh()->cycle_id)->toBe($this->cycle->id)
        ->and($sameDay->fresh()->cycle_id)->toBe($this->cycle->id)
        ->and(carried($food))->toBe(850.0);
    foreach ($after as $transaction) {
        expect($transaction->fresh()->cycle_id)->toBe($new->id)
            ->and($transaction->fresh()->week->cycle_id)->toBe($new->id);
    }
});

test('spending on payday before the salary survives when its week is removed', function () {
    // Week 4 starts on 20 December, the same day the salary arrives.
    $early = spend($this->cycle, '2026-12-20 07:00', 50);
    $week = $this->cycle->weeks()->where('week_number', 4)->sole();
    $early->update(['week_id' => $week->id]);

    $this->service->startCycleOnSalary(Carbon::parse('2026-12-20 08:00'));

    expect($early->fresh()->cycle_id)->toBe($this->cycle->id)
        ->and($early->fresh()->week->week_number)->toBe(3);
});

test('a salary older than the open cycle cannot start a new one', function () {
    $salary = pendingSalary('2026-11-20 08:00');
    $this->post(route('salary-confirmations.resolve', $salary), ['decision' => 'start_cycle'])->assertSessionHas('error');

    expect(BillingCycle::count())->toBe(1)
        ->and($this->cycle->fresh()->is_open)->toBeTrue()
        ->and($salary->fresh()->status)->toBe('pending');
});

test('a failure while closing leaves the old cycle untouched and can be retried', function () {
    $food = category('food', 1000);
    spend($this->cycle, '2026-12-07 10:00', 100, $food);
    $salary = pendingSalary('2026-12-22 08:00');

    $fail = true;
    SavingsTransfer::saving(function () use (&$fail) {
        if ($fail) {
            throw new RuntimeException('disk full');
        }
    });
    $this->post(route('salary-confirmations.resolve', $salary), ['decision' => 'start_cycle'])->assertServerError();
    expect(BillingCycle::where('is_open', true)->sole()->id)->toBe($this->cycle->id)
        ->and(CycleSnapshot::count())->toBe(0)
        ->and(carried($food))->toBe(0.0)
        ->and($salary->fresh()->status)->toBe('pending');

    $fail = false;
    $this->post(route('salary-confirmations.resolve', $salary), ['decision' => 'start_cycle'])->assertRedirect();
    expect(carried($food))->toBe(900.0)->and($salary->fresh()->status)->toBe('started_cycle');
    SavingsTransfer::flushEventListeners();
});

test('an unreachable AI service cannot undo a closed cycle', function () {
    $food = category('food', 1000);
    Setting::setValue('gemini_api_key', 'test');
    Setting::setValue('monthly_income', '5000');
    Http::fake(['generativelanguage.googleapis.com/*' => fn () => throw new RuntimeException('offline')]);

    $this->service->startCycleOnSalary(Carbon::parse('2026-12-22 08:00'));
    expect(carried($food))->toBe(1000.0)->and(BillingCycle::count())->toBe(2);
});

test('changes after closing correct the carried balances, savings and settlement', function () {
    $food = category('food', 1000);
    $home = category('home', 500, 'savings');
    $savings = category('savings', 0);
    $reserve = category('reserve', 300);
    Setting::setValue('savings_category_id', (string) $savings->id);
    Setting::setValue('overage_source_category_id', (string) $reserve->id);
    Setting::setValue('auto_settle_overages', '1');
    $purchase = spend($this->cycle, '2026-12-07 10:00', 600);

    $this->service->startCycleOnSalary(Carbon::parse('2026-12-22 08:00'));
    $balances = fn () => [carried($food), carried($home), carried($savings), carried($reserve)];
    expect($balances())->toBe([1000.0, 0.0, 500.0, 300.0]);

    // A one-time top-up after the closing must survive every correction below.
    $food->increment('carried_balance', 50);

    $this->post(route('transactions.classify', $purchase), ['category_id' => $food->id])->assertRedirect();
    expect($balances())->toBe([450.0, 0.0, 500.0, 300.0]);

    $edit = fn (array $data) => $this->put(route('transactions.update', $purchase), [
        'type' => 'purchase', 'transaction_date' => '2026-12-07T10:00', 'amount' => 600, 'category_id' => $food->id, ...$data,
    ])->assertRedirect();

    $edit(['category_id' => $home->id]);
    expect($balances())->toBe([1050.0, 0.0, 0.0, 200.0])
        ->and((float) CycleOverageSettlement::sole()->covered_amount)->toBe(100.0)
        ->and((float) SavingsTransfer::sole()->amount)->toBe(0.0);

    $edit(['amount' => 400, 'category_id' => $home->id]);
    expect($balances())->toBe([1050.0, 0.0, 100.0, 300.0])->and(CycleOverageSettlement::count())->toBe(0);

    $this->delete(route('transactions.destroy', $purchase));
    expect($balances())->toBe([1050.0, 0.0, 500.0, 300.0]);
});

test('editing a payday purchase keeps it in its own cycle', function () {
    $purchase = spend($this->cycle, '2026-12-22 07:00', 50);
    $this->service->startCycleOnSalary(Carbon::parse('2026-12-22 08:00'));

    $this->put(route('transactions.update', $purchase), ['type' => 'purchase', 'amount' => 60, 'transaction_date' => '2026-12-22T07:00']);
    expect($purchase->fresh()->cycle_id)->toBe($this->cycle->id)->and((float) $purchase->fresh()->amount)->toBe(60.0);
});

test('the Telegram report counts carried balances', function () {
    category('maid', 0)->update(['carried_balance' => 1600]);
    category('food', 1000)->update(['carried_balance' => 200]);
    Setting::setValue('telegram_webhook_secret', $secret = str_repeat('a', 32));

    $this->postJson('/api/telegram/webhook', ['callback_query' => ['id' => 'q', 'data' => 'report:all', 'message' => ['chat' => ['id' => 1]]]], ['X-Telegram-Bot-Api-Secret-Token' => $secret])->assertOk();

    Http::assertSent(fn ($request) => str_contains($request['text'] ?? '', '0 / 1,200')
        && str_contains($request['text'], '0 / 1,600')
        && str_contains($request['text'], 'إجمالي الميزانيات: 2,800'));
    $this->get(route('dashboard'))->assertOk()->assertSee('maid');
});

test('a closed cycle summary opens the transactions of each category', function () {
    $food = category('food', 1000);
    spend($this->cycle, '2026-12-07 10:00', 100, $food);
    $this->service->startCycleOnSalary(Carbon::parse('2026-12-22 08:00'));
    spend($this->service->getCurrentCycle(), '2026-12-23 10:00', 70, $food);

    $this->get(route('summary.index', ['cycle' => $this->cycle->id]))
        ->assertOk()->assertViewHas('isArchived', true)->assertSee("showTransactions({$food->id},", false);
    $this->getJson(route('summary.transactions', ['category' => $food->id, 'cycle' => $this->cycle->id]))
        ->assertOk()->assertJsonCount(1)->assertJsonPath('0.amount', '100.00');
});
