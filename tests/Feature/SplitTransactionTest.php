<?php

use App\Models\Category;
use App\Models\Transaction;
use App\Services\BillingCycleService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use App\Models\Setting;
use App\Services\TelegramService;
use Illuminate\Support\Facades\Http;

uses(RefreshDatabase::class);

test('a transfer is split across categories without changing the balance', function () {
    Http::preventStrayRequests();
    $this->withSession(['otp_verified' => true, 'otp_expires_at' => now()->addDay()]);
    $service = app(BillingCycleService::class);
    $cycle = $service->startCycleOnSalary(Carbon::parse('2026-12-01 08:00'));
    $date = Carbon::parse('2026-12-03 10:15');
    $make = fn (string $type) => Transaction::create([
        'cycle_id' => $cycle->id, 'week_id' => $service->getWeekForDate($cycle, $date)->id, 'type' => $type,
        'amount' => 1800, 'transaction_date' => $date, 'sms_raw' => 'bank sms', 'needs_reminder' => true,
    ]);
    $transfer = $make('transfer');
    $transfer->update(['telegram_message_id' => null]);
    [$car, $events, $phone] = array_map(
        fn ($name) => Category::create(['name' => $name, 'icon' => 'x', 'color' => '#000000'])->id,
        ['car', 'events', 'phone']
    );
    $parts = fn (array $amounts) => ['parts' => array_map(
        fn ($amount, $id) => ['amount' => $amount, 'category_id' => $id], $amounts, array_slice([$phone, $car, $events], 0, count($amounts))
    )];
    $url = route('transactions.split', $transfer);

    // Wrong total, a single part, zero amounts and unknown categories change nothing.
    $this->post($url, $parts([200, 1000, 500]))->assertSessionHasErrorsIn('split', 'parts');
    $this->post($url, $parts([1800]))->assertSessionHasErrorsIn('split', 'parts');
    $this->post($url, $parts([1800, 0]))->assertSessionHasErrorsIn('split', 'parts.1.amount');
    $this->post($url, ['parts' => [['amount' => 900, 'category_id' => 999], ['amount' => 900, 'category_id' => $car]]])
        ->assertSessionHasErrorsIn('split', 'parts.0.category_id');
    expect(Transaction::count())->toBe(1)->and((float) $transfer->fresh()->amount)->toBe(1800.0);

    $this->post($url, $parts([200.10, 999.90, 600]))->assertRedirect(route('transactions.index'));
    expect(Transaction::pluck('amount', 'category_id')->map(fn ($a) => (float) $a)->all())
        ->toEqual([$phone => 200.10, $car => 999.90, $events => 600.0])
        ->and(Transaction::ledgerTotal())->toBe(-1800.0)
        ->and($transfer->fresh()->category_id)->toBe($phone);
    foreach (Transaction::all() as $row) {
        expect([$row->type, $row->cycle_id, $row->week_id, $row->is_classified, $row->needs_reminder])
            ->toBe(['transfer', $cycle->id, $transfer->week_id, true, false])
            ->and($row->transaction_date->equalTo($date))->toBeTrue();
    }

    // Submitting the same form again must not split it twice.
    $this->post($url, $parts([200.10, 999.90, 600]))->assertSessionHasErrorsIn('split', 'parts');
    $this->post(route('transactions.split', $make('income')), $parts([800, 1000]))->assertSessionHasErrorsIn('split', 'parts');
    expect(Transaction::count())->toBe(4);
});

test('every expense gets the split button in Telegram', function () {
    Setting::setValue('telegram_bot_token', 'test');
    Setting::setValue('telegram_chat_id', '1');
    Http::preventStrayRequests();
    Http::fake(['api.telegram.org/*' => Http::response(['ok' => true, 'result' => ['message_id' => 5]])]);
    $service = app(BillingCycleService::class);
    $date = Carbon::parse('2026-12-03 10:15');
    $cycle = $service->startCycleOnSalary(Carbon::parse('2026-12-01 08:00'));
    $category = Category::create(['name' => 'car', 'icon' => 'x', 'color' => '#000000']);

    foreach (['transfer', 'purchase', 'atm'] as $type) {
        $transaction = Transaction::create([
            'cycle_id' => $cycle->id, 'week_id' => $service->getWeekForDate($cycle, $date)->id, 'type' => $type,
            'amount' => 1800, 'transaction_date' => $date, 'sms_raw' => 'x',
        ]);
        app(TelegramService::class)->sendClassificationMessage($transaction);
        $keyboard = json_decode(Http::recorded()->last()[0]['reply_markup'], true)['inline_keyboard'];
        expect($keyboard)->toBe([
            [['text' => 'x car', 'callback_data' => "classify:{$transaction->id}:{$category->id}"]],
            [['text' => '✂️ تقسيم', 'callback_data' => "split:{$transaction->id}"]],
        ]);
    }
});

test('a transfer is split step by step inside the Telegram chat', function () {
    Setting::setValue('telegram_bot_token', 'test');
    Setting::setValue('telegram_chat_id', '1');
    Setting::setValue('telegram_webhook_secret', $secret = str_repeat('a', 32));
    Http::preventStrayRequests();
    // Bot messages get ids 1001, 1002…; typed messages 501, 502…
    $sent = 1000;
    $typed = 500;
    Http::fake(function ($request) use (&$sent) {
        return Http::response(['ok' => true, 'result' => str_ends_with($request->url(), '/sendMessage') ? ['message_id' => ++$sent] : true]);
    });
    $service = app(BillingCycleService::class);
    $date = Carbon::parse('2026-12-03 10:15');
    $cycle = $service->startCycleOnSalary(Carbon::parse('2026-12-01 08:00'));
    [$car, $events, $phone] = array_map(
        fn ($name) => Category::create(['name' => $name, 'icon' => 'x', 'color' => '#000000'])->id, ['car', 'events', 'phone']
    );
    $transfer = Transaction::create([
        'cycle_id' => $cycle->id, 'week_id' => $service->getWeekForDate($cycle, $date)->id, 'type' => 'transfer',
        'amount' => 1800, 'transaction_date' => $date, 'sms_raw' => 'x', 'telegram_message_id' => '77',
    ]);
    $id = $transfer->id;

    $hook = fn (array $update) => $this->postJson('/api/telegram/webhook', $update, ['X-Telegram-Bot-Api-Secret-Token' => $secret])->assertOk();
    $say = function (string $text, int $chat = 1) use ($hook, &$typed) {
        $hook(['message' => ['message_id' => ++$typed, 'chat' => ['id' => $chat], 'text' => $text]]);
    };
    $deleted = fn () => Http::recorded(fn ($request) => str_ends_with($request->url(), '/deleteMessages'))
        ->flatMap(fn ($pair) => $pair[0]['message_ids'])->sort()->values()->all();
    $tap = fn (string $data, int $chat = 1) => $hook(['callback_query' => ['id' => 'q', 'data' => $data, 'message' => ['chat' => ['id' => $chat]]]]);
    $last = fn () => Http::recorded(fn ($request) => str_ends_with($request->url(), '/sendMessage'))->last()[0];

    // Strangers are ignored, and numbers mean nothing before a split starts.
    $tap("split:$id", 2);
    $tap("classify:$id:$car", 2);
    $say('1000');
    Http::assertNothingSent();
    $typed = 500;
    expect($transfer->fresh()->is_classified)->toBeFalse();

    $tap("split:$id");
    expect($last()['text'])->toContain('المتبقي: 1,800')->toContain('الجزء 1');
    foreach (['abc' => 'رقماً', '0' => 'رقماً', '2000' => 'أكبر', '1800' => 'كامل المبلغ'] as $text => $error) {
        $say((string) $text);
        expect($last()['text'])->toContain($error);
    }

    // A new number corrects the first; the old keyboard no longer counts.
    $say('900');
    $say('١٠٠٠');
    expect($last()['text'])->toContain('1,000')->and($last()['reply_markup'])->toContain("splitcat:$id:0:100000:$car");
    $tap("splitcat:$id:0:90000:$car");
    $tap("splitcat:$id:0:100000:$car");
    $tap("splitcat:$id:0:100000:$car");
    expect($last()['text'])->toContain('المتبقي: 800')->toContain('الجزء 2');

    $say('599.50');
    $tap("splitcat:$id:1:59950:$events");
    expect($last()['text'])->toContain('المتبقي: 200.50')->and(Transaction::count())->toBe(1);
    $say('200.50');
    expect($deleted())->toBe([]);
    $tap("splitcat:$id:2:20050:$phone");
    // Every step and typed amount disappears; only the original message (77) stays, showing the parts.
    expect($deleted())->toBe([...range(501, $typed), ...range(1001, $sent)])
        ->and(Transaction::pluck('amount', 'category_id')->map(fn ($a) => (float) $a)->all())
        ->toEqual([$car => 1000.0, $events => 599.5, $phone => 200.5]);
    Http::assertSent(fn ($request) => str_ends_with($request->url(), '/editMessageText')
        && $request['message_id'] === '77' && str_contains($request['text'], 'phone: 200.50'));

    // Finished, cancelled or changed elsewhere: nothing more is saved.
    $tap("splitcat:$id:2:20050:$phone");
    $tap("split:$id");
    expect(Transaction::count())->toBe(3);
    $other = $transfer->replicate()->fill(['amount' => 500, 'category_id' => null, 'is_classified' => false]);
    $other->save();
    $tap("split:{$other->id}");
    $say('100');
    $tap("splitcancel:{$other->id}");
    expect($deleted())->toContain($typed, $sent);
    $tap("splitcat:{$other->id}:0:10000:$car");
    $tap("split:{$other->id}");
    $say('100');
    $other->update(['amount' => 400]);
    $tap("splitcat:{$other->id}:0:10000:$car");
    expect($last()['text'])->toContain('انتهى هذا التقسيم')
        ->and(Transaction::count())->toBe(4)->and($other->fresh()->is_classified)->toBeFalse();
});
