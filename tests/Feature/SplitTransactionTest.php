<?php

use App\Models\Category;
use App\Models\Transaction;
use App\Services\BillingCycleService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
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
