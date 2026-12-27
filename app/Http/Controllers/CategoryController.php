<?php

namespace App\Http\Controllers;

use App\Models\Budget;
use App\Models\BudgetAlert;
use App\Models\Category;
use App\Models\Setting;
use App\Models\Transaction;
use App\Services\BillingCycleService;
use App\Services\BudgetService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class CategoryController extends Controller
{
    public function index(BillingCycleService $cycleService, BudgetService $budgetService)
    {
        $categories = Category::with('budget')->ordered()->get();
        $monthlyIncome = (float) Setting::getValue('monthly_income', '0');
        $totalBudget = $categories->sum(fn($c) => $c->budget->monthly_amount ?? 0);
        $remaining = $monthlyIncome - $totalBudget;
        $unallocatedBalance = $budgetService->getUnallocatedBalance($cycleService->getCurrentCycle());
        return view('categories.index', compact('categories', 'monthlyIncome', 'totalBudget', 'remaining', 'unallocatedBalance'));
    }

    public function updateIncome(Request $request)
    {
        $request->validate(['monthly_income' => 'required|numeric|min:0']);
        Setting::setValue('monthly_income', $request->monthly_income);
        return back()->with('success', 'تم تحديث الدخل الشهري');
    }

    public function store(Request $request)
    {
        $request->validate([
            'name' => 'required|string|max:50',
            'icon' => 'required|string|max:10',
            'color' => 'required|string|max:7',
        ]);

        $category = Category::create([
            ...$request->only('name', 'icon', 'color'),
            'rollover_type' => $request->input('rollover_type', 'rollover'),
            'sort_order' => Category::max('sort_order') + 1,
        ]);
        Budget::create([
            'category_id' => $category->id,
            'monthly_amount' => $request->input('monthly_amount', 0),
        ]);
        return back()->with('success', 'تمت إضافة الفئة');
    }

    public function update(Request $request, Category $category)
    {
        $request->validate([
            'name' => 'required|string|max:50',
            'icon' => 'required|string|max:10',
            'color' => 'required|string|max:7',
        ]);

        $category->update([
            ...$request->only('name', 'icon', 'color'),
            'show_in_weekly' => $request->has('show_in_weekly'),
            'rollover_type' => $request->input('rollover_type', $category->rollover_type),
        ]);
        Budget::updateOrCreate(
            ['category_id' => $category->id],
            ['monthly_amount' => $request->input('monthly_amount', 0)]
        );
        return back()->with('success', 'تم تحديث الفئة');
    }

    /** إضافة للدورة الحالية فقط عبر رصيد البند، دون تغيير ميزانيته الثابتة. المبلغ السالب يعيدها. */
    public function topUp(Request $request, Category $category, BillingCycleService $cycleService, BudgetService $budgetService)
    {
        $available = max(0, $budgetService->getUnallocatedBalance($cycleService->getCurrentCycle()));
        $returnable = max(0, (float) $category->carried_balance);

        $request->validate([
            'top_up_amount' => ['required', 'decimal:0,2', 'not_in:0', "min:-{$returnable}", "max:{$available}"],
        ], [
            'top_up_amount.max' => 'المتاح للتوزيع الآن ' . number_format($available, 2) . ' ريال فقط.',
            'top_up_amount.min' => 'أقصى مبلغ يمكن إرجاعه من هذا البند ' . number_format($returnable, 2) . ' ريال.',
            'top_up_amount.*' => 'أدخل مبلغاً صحيحاً غير الصفر، بحد أقصى خانتين عشريتين.',
        ]);

        // Every reserved balance must have a budget row, otherwise the reports skip it.
        Budget::firstOrCreate(['category_id' => $category->id], ['monthly_amount' => 0]);
        $amount = (float) $request->input('top_up_amount');
        $category->increment('carried_balance', $amount);

        return back()->with('success', $amount > 0
            ? 'أُضيف ' . number_format($amount, 2) . " ريال إلى {$category->name} لهذه الدورة"
            : 'أُعيد ' . number_format(-$amount, 2) . " ريال من {$category->name} إلى المتاح للتوزيع");
    }

    public function reorder(Request $request)
    {
        $data = $request->validate([
            'order' => 'required|array',
            'order.*' => 'required|integer|distinct|exists:categories,id',
        ]);

        DB::transaction(function () use ($data): void {
            foreach (array_values($data['order']) as $position => $id) {
                Category::whereKey($id)->update(['sort_order' => $position + 1]);
            }
        });

        return response()->json(['ok' => true]);
    }

    public function toggleActive(Category $category)
    {
        $category->update(['is_active' => !$category->is_active]);
        $status = $category->is_active ? 'مفعّلة' : 'معطّلة';
        return back()->with('success', "الفئة {$category->name} الآن {$status}");
    }

    public function destroy(Category $category, BillingCycleService $cycleService)
    {
        $name = $category->name;
        $cycle = $cycleService->getCurrentCycle();

        // Unclassify current cycle transactions only
        Transaction::where('category_id', $category->id)
            ->where('cycle_id', $cycle->id)
            ->update([
                'category_id' => null,
                'is_classified' => false,
                'classified_at' => null,
            ]);

        // Delete related records
        BudgetAlert::where('category_id', $category->id)->delete();
        Budget::where('category_id', $category->id)->delete();
        $category->delete();

        return back()->with('success', "تم حذف الفئة: {$name}");
    }
}
