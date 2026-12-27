<?php

use App\Models\Budget;
use App\Models\Category;
use App\Models\CycleSnapshot;
use App\Models\Setting;
use App\Models\Transaction;
use App\Services\BillingCycleService;
use App\Services\FinancialStatusService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;

uses(RefreshDatabase::class);

beforeEach(function () {
    // Cycle 11-27 → salary expected 12-27; 12-17 is ten days before it, in period 3 of 4.
    Carbon::setTestNow('2026-12-17 20:00');
    foreach (['telegram_bot_token' => 'test', 'telegram_chat_id' => '1', 'gemini_api_key' => 'k', 'telegram_webhook_secret' => str_repeat('a', 32)] as $key => $value) {
        Setting::setValue($key, $value);
    }
    $service = app(BillingCycleService::class);
    $old = [$service->startCycleOnSalary(Carbon::parse('2026-09-27')), $service->startCycleOnSalary(Carbon::parse('2026-10-27'))];
    $cycle = $service->startCycleOnSalary(Carbon::parse('2026-11-27'));

    $add = fn (string $type, float $amount, ?int $category = null) => Transaction::create([
        'cycle_id' => $cycle->id, 'week_id' => $service->getCurrentWeek()->id, 'type' => $type, 'amount' => $amount,
        'category_id' => $category, 'transaction_date' => now(), 'sms_raw' => 'x', 'is_classified' => $type === 'income' || $category,
    ]);
    $add('income', 10000);
    $add('purchase', 50);
    // name => [budget, spent, in the spending plan]
    foreach (['near' => [1000, 900, false], 'full' => [500, 499.9, false], 'over' => [300, 420, false], 'daily' => [1000, 600, true], 'savings' => [100, 200, false]] as $name => [$budget, $spent, $weekly]) {
        $category = Category::create(['name' => $name, 'icon' => 'x', 'color' => '#000000', 'show_in_weekly' => $weekly]);
        Budget::create(['category_id' => $category->id, 'monthly_amount' => $budget]);
        $add('purchase', $spent, $category->id);
        foreach ($old as $closed) {
            CycleSnapshot::create(['cycle_id' => $closed->id, 'category_id' => $category->id, 'category_name' => $name, 'category_icon' => 'x', 'category_color' => '#000000',
                'budget_amount' => $budget, 'spent_amount' => $name === 'over' ? 200 : 5000, 'remaining_amount' => 0, 'income_total' => 0, 'transaction_count' => 1, 'created_at' => now()]);
        }
    }
    Setting::setValue('savings_category_id', (string) $category->id);

    Http::preventStrayRequests();
    $this->gemini = ['candidates' => [['finishReason' => 'STOP', 'content' => ['parts' => [['text' => 'نصيحة']]]]]];
    Http::fake([
        'api.telegram.org/*' => Http::response(['ok' => true, 'result' => ['message_id' => 9]]),
        'generativelanguage.googleapis.com/*' => fn () => Http::response($this->gemini),
    ]);
    $this->say = fn (string $text) => $this->postJson('/api/telegram/webhook', ['message' => ['message_id' => 1, 'chat' => ['id' => 1], 'text' => $text]],
        ['X-Telegram-Bot-Api-Secret-Token' => str_repeat('a', 32)])->assertOk();
    $this->calls = fn (string $end) => Http::recorded(fn ($request) => str_ends_with($request->url(), $end))->map(fn ($pair) => $pair[0])->values();
});

test('the summary shows only what needs attention, most serious first', function () {
    ($this->say)('📊 الملخص');
    $text = ($this->calls)('/sendMessage')->sole()['text'];

    // daily: 1,000 over the last two periods allows 500, so 600 is 100 over the period's share.
    expect($text)->toContain('الفترة 3 من 4', 'الرصيد المتوقع: 7,330', '2,620 من 2,900 (90%)', 'باقي 10 يوم')
        ->toContain("🔴 x over: تجاوز الميزانية بـ 120\n⚠️ x daily: تجاوز حصة الفترة بـ 100\n⚠️ x near: قريب من الحد، المتبقي 100")
        ->toContain('ضمن الحد: 2 من 5', 'غير مصنف: 1 (50 ريال)')
        ->not->toContain('full', 'savings');
});

test('start pins the two buttons and describes the commands', function () {
    ($this->say)('/start');
    expect(json_decode(($this->calls)('/sendMessage')->sole()['reply_markup'], true)['keyboard'])
        ->toBe([[['text' => '📊 الملخص'], ['text' => '🤖 نصيحة مالية']]])
        ->and(array_column(($this->calls)('/setMyCommands')->sole()['commands'], 'command'))->toBe(['report', 'advice']);
});

test('advice sends calculated facts and removes the waiting message', function () {
    ($this->say)('🤖 نصيحة مالية');

    $request = ($this->calls)(':generateContent')->sole();
    expect($request['systemInstruction']['parts'][0]['text'])->toContain('الفترة 3 من 4')->not->toContain('{week}');
    preg_match('/\{.*\}/s', $request['contents'][0]['parts'][0]['text'], $json);
    expect(json_decode($json[0], true))->toBe([
        'days_to_salary' => 10, 'days_left_in_period' => 2,
        'account_balance' => 7330, 'unreserved_balance' => 6830, 'budget_shortfall' => 0, 'daily_allowance' => 40,
        'alerts' => [
            ['category' => 'over', 'type' => 'تجاوز الميزانية', 'exceeded_by' => 120],
            ['category' => 'daily', 'type' => 'تجاوز حصة الفترة', 'exceeded_by' => 100],
            ['category' => 'near', 'type' => 'قريب من الحد', 'remaining' => 100],
        ],
        'above_usual' => [['category' => 'over', 'spent' => 420, 'usual_full_cycle' => 200]],
        'unclassified' => ['count' => 1, 'amount' => 50],
    ])->and(($this->calls)('/sendMessage')->pluck('text')->all())->toBe(['⏳ أحلل مصاريفك…', 'نصيحة'])
        ->and(($this->calls)('/deleteMessages')->sole()['message_ids'])->toBe([9]);
});

test('a shortfall in the account lowers the daily allowance', function () {
    $status = fn () => app(FinancialStatusService::class)->current();
    Setting::setValue('balance_adjustment', (string) -($status()['unallocated'] + 100));
    expect($status()['unallocated'])->toBe(-100.0)->and($status()['daily_allowance'])->toEqual(30);
});

test('an incomplete AI reply is replaced by an apology', function () {
    $this->gemini['candidates'][0]['finishReason'] = 'MAX_TOKENS';
    ($this->say)('/advice');
    expect(($this->calls)('/sendMessage')->last()['text'])->toContain('تعذر')
        ->and(($this->calls)('/deleteMessages'))->toHaveCount(1);
});
