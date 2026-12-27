<?php

namespace App\Http\Controllers;

use App\Models\Category;
use App\Models\Transaction;
use App\Services\BillingCycleService;
use App\Services\BudgetService;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class TransactionController extends Controller
{
    public function __construct(
        private BillingCycleService $cycleService,
        private BudgetService $budgetService,
    ) {}

    public function index(Request $request)
    {
        $cycle = $this->cycleService->getCurrentCycle();
        $week = $this->cycleService->getCurrentWeek();

        $query = Transaction::with('category')->orderByDesc('transaction_date');

        $filter = $request->get('filter', 'all');

        switch ($filter) {
            case 'week':
                $query->where('week_id', $week->id);
                break;
            case 'month':
                $query->where('cycle_id', $cycle->id);
                break;
            case 'purchase':
                $query->where('type', 'purchase');
                break;
            case 'transfer':
                $query->where('type', 'transfer');
                break;
            case 'atm':
                $query->where('type', 'atm');
                break;
        }

        $transactions = $query->paginate(20);
        $categories = Category::where('is_active', true)->ordered()->get();

        return view('transactions.index', compact('transactions', 'categories', 'filter'));
    }

    public function export(Request $request)
    {
        $cycle = $this->cycleService->getCurrentCycle();
        $week = $this->cycleService->getCurrentWeek();

        $query = Transaction::with(['category', 'cycle', 'week'])->orderByDesc('transaction_date');

        $filter = $request->get('filter', 'all');

        switch ($filter) {
            case 'week':
                $query->where('week_id', $week->id);
                break;
            case 'month':
                $query->where('cycle_id', $cycle->id);
                break;
            case 'purchase':
                $query->where('type', 'purchase');
                break;
            case 'transfer':
                $query->where('type', 'transfer');
                break;
            case 'atm':
                $query->where('type', 'atm');
                break;
            case 'income':
                $query->where('type', 'income');
                break;
        }

        $transactions = $query->get();

        $filterSuffix = $filter !== 'all' ? "_{$filter}" : '_all';
        $filename = 'banksms_transactions' . $filterSuffix . '_' . now()->format('Y-m-d') . '.csv';

        return response()->streamDownload(function () use ($transactions) {
            $handle = fopen('php://output', 'w');

            // UTF-8 BOM so Excel opens Arabic properly
            fputs($handle, "\xEF\xBB\xBF");

            fputcsv($handle, [
                'معرف العملية',
                'التاريخ',
                'الوقت',
                'الدورة المالية',
                'الأسبوع',
                'نوع العملية',
                'المبلغ (SAR)',
                'المتجر / الجهة',
                'الفئة',
                'طريقة الدفع',
                'آخر 4 أرقام',
                'حالة التصنيف',
                'نص الرسالة البنكية',
            ]);

            foreach ($transactions as $tx) {
                $cycleLabel = $tx->cycle
                    ? $tx->cycle->start_date->format('Y-m-d') . ' إلى ' . ($tx->cycle->end_date ? $tx->cycle->end_date->format('Y-m-d') : 'مفتوحة')
                    : 'غير محدد';

                $typeLabel = match ($tx->type) {
                    'purchase' => 'مشتريات',
                    'income' => 'دخل / راتب',
                    'transfer' => 'تحويل',
                    'atm' => 'سحب صراف',
                    default => $tx->type,
                };

                fputcsv($handle, [
                    $tx->id,
                    $tx->transaction_date ? $tx->transaction_date->format('Y-m-d') : '',
                    $tx->transaction_date ? $tx->transaction_date->format('H:i') : '',
                    $cycleLabel,
                    $tx->week ? 'الأسبوع ' . $tx->week->week_number : '',
                    $typeLabel,
                    number_format((float) $tx->amount, 2, '.', ''),
                    $tx->merchant ?? '',
                    $tx->category ? $tx->category->name : ($tx->is_classified ? 'غير مخصص' : 'غير مصنف'),
                    $tx->payment_method ?? '',
                    $tx->card_last4 ?? '',
                    $tx->is_classified ? 'مصنفة' : 'غير مصنفة',
                    $tx->sms_raw ?? '',
                ]);
            }

            fclose($handle);
        }, $filename, [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Content-Disposition' => "attachment; filename=\"{$filename}\"",
        ]);
    }

    public function create()
    {
        $categories = Category::where('is_active', true)->ordered()->get();
        return view('transactions.create', compact('categories'));
    }

    public function store(Request $request)
    {
        $request->validate([
            'amount' => 'required|numeric|min:0.01',
            'merchant' => 'nullable|string|max:255',
            'type' => 'required|in:purchase,transfer,atm,income',
            'category_id' => 'nullable|exists:categories,id',
            'transaction_date' => 'required|date',
        ]);

        $date = Carbon::parse($request->transaction_date);
        $cycle = $this->cycleService->getCycleForDate($date);
        $week = $this->cycleService->getWeekForDate($cycle, $date);
        $isIncome = $request->type === 'income';
        $categoryId = $isIncome ? null : $request->category_id;

        $transaction = Transaction::create([
            'cycle_id' => $cycle->id,
            'week_id' => $week->id,
            'type' => $request->type,
            'amount' => $request->amount,
            'merchant' => $request->merchant,
            'category_id' => $categoryId,
            'transaction_date' => $date,
            'is_classified' => $isIncome || (bool) $categoryId,
            'classified_at' => ($isIncome || $categoryId) ? now() : null,
            'needs_reminder' => !$categoryId && in_array($request->type, ['purchase', 'transfer', 'atm']),
            'sms_raw' => 'إدخال يدوي',
        ]);

        if ($transaction->is_classified && !$isIncome) {
            $this->budgetService->checkAndAlert($transaction->load(['category', 'cycle', 'week']));
        }

        return redirect()->route('transactions.index')->with('success', 'تم إضافة العملية بنجاح');
    }

    public function edit(Transaction $transaction)
    {
        $categories = Category::where('is_active', true)->ordered()->get();
        return view('transactions.edit', compact('transaction', 'categories'));
    }

    public function update(Request $request, Transaction $transaction)
    {
        $request->validate([
            'amount' => 'required|numeric|min:0.01',
            'merchant' => 'nullable|string|max:255',
            'type' => 'required|in:purchase,transfer,atm,income',
            'category_id' => 'nullable|exists:categories,id',
            'transaction_date' => 'required|date',
        ]);

        $date = Carbon::parse($request->transaction_date);
        // Keep the cycle unless the date changed: spending on payday but before the salary
        // belongs to the previous cycle, which the date alone cannot tell.
        $period = [];
        if (!$date->isSameMinute($transaction->transaction_date)) {
            $cycle = $this->cycleService->getCycleForDate($date);
            $period = ['cycle_id' => $cycle->id, 'week_id' => $this->cycleService->getWeekForDate($cycle, $date)->id];
        }
        $isIncome = $request->type === 'income';
        $categoryId = $isIncome ? null : $request->category_id;

        $transaction->update([
            ...$period,
            'type' => $request->type,
            'amount' => $request->amount,
            'merchant' => $request->merchant,
            'category_id' => $categoryId,
            'transaction_date' => $date,
            'is_classified' => $isIncome || (bool) $categoryId,
            'classified_at' => ($isIncome || $categoryId) ? now() : null,
            'needs_reminder' => !$categoryId && in_array($request->type, ['purchase', 'transfer', 'atm']),
        ]);

        return redirect()->route('transactions.index')->with('success', 'تم تحديث العملية بنجاح');
    }

    public function destroy(Transaction $transaction)
    {
        $transaction->delete();
        return redirect()->route('transactions.index')->with('success', 'تم حذف العملية');
    }

    /** يوزّع عملية واحدة على عدة بنود دون تغيير مجموعها أو تاريخها. */
    public function split(Request $request, Transaction $transaction)
    {
        $data = $request->validateWithBag('split', [
            'parts' => 'required|array|min:2|max:10',
            'parts.*.amount' => 'required|numeric|decimal:0,2|min:0.01',
            'parts.*.category_id' => 'required|integer|exists:categories,id',
        ], [
            'parts.*' => 'اكتب مبلغاً صحيحاً واختر بنداً لكل جزء، بحد أدنى جزآن وحد أقصى 10.',
            'parts.*.*' => 'اكتب مبلغاً صحيحاً واختر بنداً لكل جزء.',
        ]);

        $saved = DB::transaction(function () use ($data, $transaction) {
            // The lock makes a double tap fail the total check instead of splitting twice.
            $original = Transaction::lockForUpdate()->findOrFail($transaction->id);
            $cents = fn ($amount) => (int) round((float) $amount * 100);
            $total = array_sum(array_map(fn ($part) => $cents($part['amount']), $data['parts']));

            if ($original->type === 'income' || $total !== $cents($original->amount)) {
                throw ValidationException::withMessages([
                    'parts' => $original->type === 'income'
                        ? 'لا يمكن تقسيم الدخل.'
                        : 'مجموع الأجزاء ' . number_format($total / 100, 2) . ' لا يساوي مبلغ العملية ' . number_format($original->amount, 2) . '.',
                ])->errorBag('split');
            }

            $saved = [];
            foreach (array_values($data['parts']) as $index => $part) {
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
            foreach ($saved as $index => $row) {
                $row = $row->fresh(['category', 'cycle', 'week']);
                if ($index === 0) {
                    app(\App\Services\TelegramService::class)->updateClassifiedMessage($row);
                }
                $this->budgetService->checkAndAlert($row);
            }
        } catch (\Throwable $e) {
            report($e);
        }

        return redirect()->route('transactions.index')->with('success', 'تم تقسيم العملية إلى ' . count($saved) . ' أجزاء');
    }

    public function classify(Request $request, Transaction $transaction)
    {
        $request->validate(['category_id' => 'required|exists:categories,id']);

        $transaction->update([
            'category_id' => $request->category_id,
            'is_classified' => true,
            'classified_at' => now(),
            'needs_reminder' => false,
        ]);

        // Update Telegram message
        $fresh = $transaction->fresh(['category', 'cycle', 'week']);
        try {
            app(\App\Services\TelegramService::class)->updateClassifiedMessage($fresh);
        } catch (\Exception $e) {
            // Telegram update is non-critical
        }

        // Check budget alerts
        app(BudgetService::class)->checkAndAlert($fresh);

        return back()->with('success', 'تم التصنيف بنجاح');
    }
}
