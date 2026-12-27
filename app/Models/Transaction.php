<?php

namespace App\Models;

use App\Services\CycleClosingService;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\DB;

class Transaction extends Model
{
    protected $fillable = [
        'cycle_id', 'week_id', 'category_id', 'type', 'amount',
        'merchant', 'card_last4', 'payment_method', 'transaction_date',
        'sms_raw', 'is_classified', 'classified_at', 'telegram_message_id',
        'needs_reminder',
    ];

    protected $casts = [
        'amount' => 'decimal:2',
        'transaction_date' => 'datetime',
        'is_classified' => 'boolean',
        'classified_at' => 'datetime',
        'needs_reminder' => 'boolean',
    ];

    /** أي تغيير مالي في دورة مغلقة يعيد مطابقة أرشيفها والأرصدة المرحّلة منها. */
    protected static function booted(): void
    {
        $refresh = function (Transaction $transaction): void {
            $cycleIds = array_unique(array_filter([$transaction->getOriginal('cycle_id'), $transaction->cycle_id]));
            foreach (BillingCycle::whereKey($cycleIds)->where('is_open', false)->get() as $cycle) {
                app(CycleClosingService::class)->refresh($cycle);
            }
        };

        static::created($refresh);
        static::deleted($refresh);
        static::updated(function (Transaction $transaction) use ($refresh): void {
            if ($transaction->wasChanged(['cycle_id', 'category_id', 'type', 'amount', 'is_classified'])) {
                $refresh($transaction);
            }
        });
    }

    /** صافي كل العمليات المسجلة: الدخل ناقص المصروف، بلا علاقة بالميزانيات أو إغلاق الدورات. */
    public static function ledgerTotal(): float
    {
        return round((float) static::sum(DB::raw("CASE WHEN type = 'income' THEN amount ELSE -amount END")), 2);
    }

    /** الرصيد المتوقع في الحساب = صافي العمليات + فرق آخر مطابقة مع البنك. */
    public static function accountBalance(): float
    {
        return round(static::ledgerTotal() + (float) Setting::getValue('balance_adjustment', '0'), 2);
    }

    public function cycle(): BelongsTo
    {
        return $this->belongsTo(BillingCycle::class, 'cycle_id');
    }

    public function week(): BelongsTo
    {
        return $this->belongsTo(BillingWeek::class, 'week_id');
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(Category::class);
    }
}
