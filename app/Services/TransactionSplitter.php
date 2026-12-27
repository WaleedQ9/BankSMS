<?php

namespace App\Services;

use App\Models\Transaction;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class TransactionSplitter
{
    public function __construct(
        private TelegramService $telegram,
        private BudgetService $budgetService,
    ) {}

    /**
     * يوزّع عملية واحدة على عدة بنود دون تغيير مجموعها أو تاريخها.
     *
     * @param  array<int, array{amount: float|string, category_id: int|string}>  $parts
     * @return list<Transaction>
     */
    public function split(Transaction $transaction, array $parts): array
    {
        $saved = DB::transaction(function () use ($transaction, $parts) {
            // The lock makes a double tap fail the total check instead of splitting twice.
            $original = Transaction::lockForUpdate()->findOrFail($transaction->id);
            $total = array_sum(array_map(fn ($part) => self::cents($part['amount']), $parts));

            if ($original->type === 'income' || $total !== self::cents($original->amount)) {
                throw ValidationException::withMessages([
                    'parts' => $original->type === 'income'
                        ? 'لا يمكن تقسيم الدخل.'
                        : 'مجموع الأجزاء ' . number_format($total / 100, 2) . ' لا يساوي مبلغ العملية ' . number_format($original->amount, 2) . '.',
                ]);
            }

            $saved = [];
            foreach (array_values($parts) as $index => $part) {
                // The first part stays on the original so its bank message is still linked.
                $row = $index === 0 ? $original : $original->replicate(['telegram_message_id']);
                $row->fill([
                    'amount' => $part['amount'],
                    'category_id' => $part['category_id'],
                    'is_classified' => true,
                    'classified_at' => now(),
                    'needs_reminder' => false,
                ])->save();
                $saved[] = $row;
            }

            return $saved;
        });

        // Telegram is non-critical: the split is already saved.
        try {
            $saved = array_map(fn ($row) => $row->fresh(['category', 'cycle', 'week']), $saved);
            $this->telegram->updateSplitMessage($saved);
            foreach ($saved as $row) {
                $this->budgetService->checkAndAlert($row);
            }
        } catch (\Throwable $e) {
            report($e);
        }

        return $saved;
    }

    public static function cents(float|string $amount): int
    {
        return (int) round((float) $amount * 100);
    }
}
