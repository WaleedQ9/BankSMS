<?php

namespace App\Services;

use App\Models\Category;
use App\Models\Transaction;
use Illuminate\Support\Facades\Cache;
use Illuminate\Validation\ValidationException;

/**
 * تقسيم العملية داخل المحادثة: مبلغ ثم بند، ويتكرر حتى ينتهي المتبقي.
 * لا يُحفظ شيء في العمليات قبل اكتمال آخر جزء، وتُحذف رسائل الخطوات عند الانتهاء أو الإلغاء.
 */
class TelegramSplitWizard
{
    // ponytail: one draft at a time (single user, one chat); key it by chat id if that ever changes.
    private const KEY = 'telegram_split_draft';
    private const MAX_PARTS = 10;

    public function __construct(
        private TelegramService $telegram,
        private TransactionSplitter $splitter,
    ) {}

    public function start(int $transactionId): void
    {
        $transaction = Transaction::find($transactionId);
        if (!$transaction || $transaction->is_classified || $transaction->type === 'income') {
            $this->telegram->sendMessage('هذه العملية غير موجودة أو مصنفة مسبقاً.');
            return;
        }

        $this->close(Cache::get(self::KEY));
        $this->prompt([
            'id' => $transaction->id,
            'total' => TransactionSplitter::cents($transaction->amount),
            'parts' => [],
            'pending' => null,
            'messages' => [],
        ]);
    }

    public function handleText(string $text, ?int $messageId): void
    {
        if (!$draft = $this->draft()) {
            return;
        }
        $draft['messages'][] = $messageId;

        $amount = $this->parseCents($text);
        $remaining = $this->remaining($draft);
        $isLastSlot = count($draft['parts']) === self::MAX_PARTS - 1;

        $error = match (true) {
            $amount === null => 'اكتب المبلغ رقماً فقط، مثل 1000 أو 99.50',
            $amount > $remaining => 'المبلغ أكبر من المتبقي.',
            !$draft['parts'] && $amount === $remaining => 'هذا كامل المبلغ. اكتب مبلغاً أقل، أو ألغِ التقسيم وصنّف العملية من أزرارها.',
            $isLastSlot && $amount !== $remaining => 'هذا آخر جزء مسموح (10 أجزاء)، فاكتب المتبقي كاملاً.',
            default => null,
        };
        if ($error) {
            $this->prompt([...$draft, 'pending' => null], $error);
            return;
        }

        // Typing another number before choosing the category corrects the amount.
        $draft['pending'] = $amount;
        $this->prompt($draft);
    }

    public function chooseCategory(int $transactionId, int $index, int $cents, int $categoryId): void
    {
        $draft = $this->draft();
        if (!$draft || $draft['id'] !== $transactionId) {
            $this->telegram->sendMessage('انتهى هذا التقسيم. اضغط ✂️ تقسيم تحت رسالة العملية للبدء من جديد.');
            return;
        }

        $category = Category::where('is_active', true)->find($categoryId);
        // A repeated tap or an old keyboard must not add a part: show the current step again.
        if (!$category || $index !== count($draft['parts']) || $cents !== $draft['pending']) {
            $this->prompt($draft);
            return;
        }

        $draft['parts'][] = ['cents' => $cents, 'category_id' => $category->id, 'label' => "{$category->icon} {$category->name}"];
        $draft['pending'] = null;

        if ($this->remaining($draft) > 0) {
            $this->prompt($draft);
            return;
        }

        try {
            [$original] = $this->splitter->split(Transaction::findOrFail($draft['id']), array_map(
                fn ($part) => ['amount' => $part['cents'] / 100, 'category_id' => $part['category_id']],
                $draft['parts']
            ));
        } catch (ValidationException $e) {
            $this->close($draft);
            $this->telegram->sendMessage("لم يُحفظ التقسيم.\n" . $e->getMessage());
            return;
        }
        $this->close($draft);
        // The original message already shows the parts; confirm separately only when there is none.
        if (!$original->telegram_message_id) {
            $this->telegram->sendMessage("✅ تم تقسيم العملية\n" . $this->summary($draft));
        }
    }

    public function cancel(int $transactionId): void
    {
        $draft = $this->draft();
        if ($draft && $draft['id'] === $transactionId) {
            // The steps disappear and the original message keeps its buttons.
            $this->close($draft);
            return;
        }
        $this->telegram->sendMessage('انتهى هذا التقسيم من قبل.');
    }

    private function prompt(array $draft, string $error = ''): void
    {
        $index = count($draft['parts']);
        $text = $error ? "⚠️ {$error}\n\n" : '';
        if ($index) {
            $text .= $this->summary($draft) . "\n━━━━━━━━━━━━━\n";
        }

        $keyboard = [];
        if ($draft['pending'] !== null) {
            $text .= 'اختر بند الجزء ' . ($index + 1) . ' بمبلغ ' . $this->money($draft['pending']) . ' ريال:';
            $keyboard = $this->telegram->categoryKeyboard(
                fn (Category $category) => "splitcat:{$draft['id']}:{$index}:{$draft['pending']}:{$category->id}"
            );
        } else {
            $text .= 'المتبقي: ' . $this->money($this->remaining($draft)) . " ريال\n"
                . 'اكتب مبلغ الجزء ' . ($index + 1) . ':';
        }
        $keyboard[] = [['text' => '✕ إلغاء التقسيم', 'callback_data' => "splitcancel:{$draft['id']}"]];

        $draft['messages'][] = $this->telegram->sendMessage($text, $keyboard);
        Cache::put(self::KEY, $draft, now()->addHour());
    }

    /** Forget the draft and remove its messages from the chat. */
    private function close(?array $draft): void
    {
        Cache::forget(self::KEY);
        // Cleaning up is cosmetic: it must never fail a saved split.
        rescue(fn () => $this->telegram->deleteMessages(array_values(array_filter($draft['messages'] ?? []))));
    }

    /** The draft, unless the transaction was classified, edited or deleted meanwhile. */
    private function draft(): ?array
    {
        if (!$draft = Cache::get(self::KEY)) {
            return null;
        }

        $transaction = Transaction::find($draft['id']);
        if (!$transaction || $transaction->is_classified || TransactionSplitter::cents($transaction->amount) !== $draft['total']) {
            $this->close($draft);
            return null;
        }

        return $draft;
    }

    private function remaining(array $draft): int
    {
        return $draft['total'] - array_sum(array_column($draft['parts'], 'cents'));
    }

    private function summary(array $draft): string
    {
        return implode("\n", array_map(fn ($part) => "{$part['label']}: {$this->money($part['cents'])}", $draft['parts']));
    }

    private function money(int $cents): string
    {
        return number_format($cents / 100, $cents % 100 ? 2 : 0);
    }

    /** Accepts Arabic digits and thousands separators: 1000 / 1,000.50 / ١٠٠٠٫٥ */
    private function parseCents(string $text): ?int
    {
        $text = strtr(trim($text), [
            '٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4',
            '٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9', '٫' => '.', '٬' => ',',
        ]);
        if (!preg_match('/^(\d{1,9}|\d{1,3}(,\d{3}){1,2})(\.\d{1,2})?$/', $text)) {
            return null;
        }

        return TransactionSplitter::cents(str_replace(',', '', $text)) ?: null;
    }
}
