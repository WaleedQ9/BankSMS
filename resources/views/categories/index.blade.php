@extends('layouts.app')

@section('title', 'إدارة الفئات')
@section('page-title', 'إدارة الفئات')
@section('page-subtitle', $categories->count() . ' فئة')

@section('content')
    @if(session('success'))
        <div class="alert-toast success">{{ session('success') }}</div>
    @endif

    @error('top_up_amount')
        <div class="alert-toast error">{{ $message }}</div>
    @enderror

    <!-- Money in the account that no category has reserved -->
    <div class="card-main mb-3">
        <div class="d-flex justify-content-between align-items-center">
            <span style="font-size:0.9rem;font-weight:700;">المتاح للتوزيع الآن</span>
            <span style="font-weight:800;font-size:1.2rem;color:{{ $unallocatedBalance >= 0 ? 'var(--success, #059669)' : 'var(--danger, #DC2626)' }};">{{ number_format($unallocatedBalance, 2) }} ريال</span>
        </div>
        <div style="font-size:0.72rem;color:var(--text-muted);margin-top:4px;">
            رصيد الحساب بعد خصم المتبقي داخل البنود. أضف منه إلى أي بند لهذه الدورة، أو اتركه كما هو.
        </div>
    </div>

    <!-- Monthly Income -->
    <div class="card-main mb-3">
        <div class="section-title">الدخل الشهري المتوقع</div>
        <form method="POST" action="{{ route('categories.updateIncome') }}" class="d-flex align-items-center gap-2">
            @csrf
            <input type="number" name="monthly_income" value="{{ $monthlyIncome }}" class="form-control" style="max-width:160px;font-weight:700;" min="0" step="1">
            <span style="font-size:0.85rem;color:var(--text-muted);">ريال</span>
            <button type="submit" class="btn btn-accent btn-sm px-3">حفظ</button>
        </form>
    </div>

    <!-- Budget Summary -->
    <div class="card-main mb-3" style="background: linear-gradient(135deg, #f5f0eb, #fff);">
        <div class="d-flex justify-content-between mb-2">
            <span style="font-size:0.85rem;color:var(--text-secondary);">الدخل الشهري المتوقع</span>
            <span style="font-weight:700;">{{ number_format($monthlyIncome, 0) }} ريال</span>
        </div>
        <div class="d-flex justify-content-between mb-2">
            <span style="font-size:0.85rem;color:var(--text-secondary);">الميزانيات الثابتة (تتكرر كل دورة)</span>
            <span style="font-weight:700;">{{ number_format($totalBudget, 0) }} ريال</span>
        </div>
        <hr style="border-color:var(--border);margin:8px 0;">
        <div class="d-flex justify-content-between">
            <span style="font-size:0.9rem;font-weight:700;">المتبقي من الدخل المتوقع</span>
            <span style="font-weight:800;font-size:1.1rem;color:{{ $remaining >= 0 ? 'var(--success, #059669)' : 'var(--danger, #DC2626)' }};">{{ number_format($remaining, 0) }} ريال</span>
        </div>
        @if($monthlyIncome > 0)
            <div class="budget-progress mt-2">
                <div class="fill" style="width: {{ min(round(($totalBudget / $monthlyIncome) * 100), 100) }}%; background: {{ $remaining >= 0 ? '#8B6F4E' : '#DC2626' }};"></div>
            </div>
            <div style="text-align:left;font-size:0.7rem;color:var(--text-muted);">{{ round(($totalBudget / $monthlyIncome) * 100) }}% مخصص</div>
        @endif
        @if($remaining < 0)
            <div style="font-size:0.72rem;color:var(--danger, #DC2626);margin-top:6px;">
                ميزانياتك الثابتة أعلى من دخلك المتوقع بـ {{ number_format(-$remaining, 2) }} ريال، وستتكرر كل دورة.
                إذا كانت الزيادة لهذه الدورة فقط، أعد الميزانية كما كانت واستخدم «إضافة لمرة واحدة» داخل البند.
            </div>
        @endif
    </div>

    <!-- Add New Category -->
    <div class="card-main mb-4">
        <div class="section-title">إضافة فئة جديدة</div>
        <form method="POST" action="{{ route('categories.store') }}">
            @csrf
            <div class="row g-2 align-items-end">
                <div class="col-2">
                    <label class="form-label">أيقونة</label>
                    <input type="text" name="icon" class="form-control text-center" placeholder="🛒" required>
                </div>
                <div class="col-4">
                    <label class="form-label">الاسم</label>
                    <input type="text" name="name" class="form-control" placeholder="اسم الفئة" required>
                </div>
                <div class="col-3">
                    <label class="form-label">الميزانية</label>
                    <input type="number" name="monthly_amount" class="form-control" placeholder="0" min="0" step="1" value="0">
                </div>
                <div class="col-1">
                    <label class="form-label">لون</label>
                    <input type="color" name="color" class="form-control form-control-color p-1" value="#8B6F4E" style="height:38px;">
                </div>
                <div class="col-2">
                    <button type="submit" class="btn btn-accent w-100">إضافة</button>
                </div>
            </div>
            <div class="d-flex align-items-center gap-3 mt-2" style="font-size:0.8rem;">
                <span style="color:var(--text-muted);">المتبقي:</span>
                <label class="d-flex align-items-center gap-1" style="cursor:pointer;">
                    <input type="radio" name="rollover_type" value="rollover" checked style="accent-color:#059669;"> 🟢 يرحّل
                </label>
                <label class="d-flex align-items-center gap-1" style="cursor:pointer;">
                    <input type="radio" name="rollover_type" value="savings" style="accent-color:#3B82F6;"> 🔵 ادخار
                </label>
            </div>
        </form>
    </div>

    <!-- Categories List -->
    <div class="d-flex justify-content-between mb-2" style="font-size:0.75rem;color:var(--text-muted);">
        <span>اسحب ☰ لترتيب البنود</span>
        <span id="orderStatus" role="status"></span>
    </div>
    <div id="categoryList">
    @foreach($categories as $cat)
        <div class="card-main" data-id="{{ $cat->id }}" style="border-right: 4px solid {{ $cat->color }}; opacity: {{ $cat->is_active ? '1' : '0.5' }};">
            <form method="POST" action="{{ route('categories.update', $cat) }}">
                @csrf
                <div class="d-flex align-items-center gap-2 flex-wrap">
                    <input type="text" name="icon" value="{{ $cat->icon }}" class="form-control text-center p-1" style="width:45px;font-size:1.3rem;background:transparent;border:none;">
                    <input type="text" name="name" value="{{ $cat->name }}" class="form-control" style="flex:1;min-width:100px;font-weight:700;">
                    <input type="color" name="color" value="{{ $cat->color }}" class="form-control form-control-color p-1" style="width:40px;height:38px;">
                    <div class="d-flex align-items-center gap-1" style="min-width:130px;">
                        <input type="number" name="monthly_amount" value="{{ $cat->budget->monthly_amount ?? 0 }}" class="form-control py-1" style="width:90px;font-size:0.85rem;" min="0" step="1">
                        <span style="font-size:0.7rem;color:var(--text-muted);">ر.س</span>
                    </div>
                    <label class="d-flex align-items-center gap-1" style="font-size:0.7rem;color:var(--text-muted);cursor:pointer;white-space:nowrap;">
                        <input type="checkbox" name="show_in_weekly" value="1" {{ $cat->show_in_weekly ? 'checked' : '' }} style="accent-color:var(--accent);">
                        ضمن خطة الصرف
                    </label>
                    <select name="rollover_type" class="form-select py-0 px-1" style="width:auto;font-size:0.7rem;height:28px;">
                        <option value="rollover" {{ ($cat->rollover_type ?? 'rollover') === 'rollover' ? 'selected' : '' }}>🟢 يرحّل</option>
                        <option value="savings" {{ ($cat->rollover_type ?? 'rollover') === 'savings' ? 'selected' : '' }}>🔵 ادخار</option>
                    </select>
                    <button type="submit" class="btn btn-outline py-1 px-2" style="font-size:0.75rem;">حفظ</button>
                </div>
            </form>
            <div class="d-flex justify-content-between align-items-center mt-2" style="font-size:0.75rem;color:var(--text-muted);">
                <div class="d-flex align-items-center gap-1">
                    <button type="button" class="drag-handle" aria-label="ترتيب {{ $cat->name }}، اسحب أو استخدم السهمين أعلى وأسفل">☰</button>
                    <span>{{ $cat->transactions()->count() }} عملية</span>
                    @if(($cat->carried_balance ?? 0) > 0)
                        <span style="color:var(--success);margin-right:8px;">مرحّل وإضافات: {{ number_format($cat->carried_balance, 0) }}</span>
                    @endif
                </div>
                <div class="d-flex gap-3">
                    <form method="POST" action="{{ route('categories.toggle', $cat) }}" class="d-inline">
                        @csrf
                        <button type="submit" class="btn p-0 border-0" style="font-size:0.75rem;color:{{ $cat->is_active ? 'var(--danger)' : 'var(--success)' }};">
                            {{ $cat->is_active ? 'تعطيل' : 'تفعيل' }}
                        </button>
                    </form>
                    <form method="POST" action="{{ route('categories.destroy', $cat) }}" class="d-inline" onsubmit="return confirm('حذف فئة {{ $cat->name }}؟ العمليات في الشهر الحالي سترجع غير مصنفة.')">
                        @csrf
                        <button type="submit" class="btn p-0 border-0" style="font-size:0.75rem;color:var(--danger);">حذف</button>
                    </form>
                </div>
            </div>
            @if($cat->is_active)
                <details class="mt-2" style="font-size:0.75rem;">
                    <summary style="cursor:pointer;color:var(--accent);font-weight:700;">إضافة لمرة واحدة</summary>
                    <form method="POST" action="{{ route('categories.topUp', $cat) }}" class="d-flex align-items-center gap-2 mt-2">
                        @csrf
                        <input type="number" name="top_up_amount" class="form-control py-1" style="max-width:130px;font-size:0.85rem;" step="0.01" dir="ltr" placeholder="المبلغ" aria-label="مبلغ الإضافة إلى {{ $cat->name }}" required>
                        <button type="submit" class="btn btn-accent btn-sm px-3">إضافة</button>
                    </form>
                    <div style="color:var(--text-muted);margin-top:4px;">لا تتكرر الدورة القادمة. للتراجع اكتب المبلغ بالسالب.</div>
                </details>
            @endif
        </div>
    @endforeach
    </div>
@endsection

@push('styles')
    <style>
        .drag-handle {
            width: 44px;
            height: 44px;
            border: 0;
            background: transparent;
            color: var(--text-secondary);
            font-size: 1.2rem;
            cursor: grab;
            touch-action: none;
        }

        .drag-ghost { opacity: .4; }
    </style>
@endpush

@push('scripts')
    <script src="https://cdn.jsdelivr.net/npm/sortablejs@1.15.6/Sortable.min.js"></script>
    <script>
        (() => {
            const list = document.getElementById('categoryList');
            const status = document.getElementById('orderStatus');
            const currentOrder = () => [...list.children].map(card => card.dataset.id);
            let saving = Promise.resolve();

            // Saves run one after another so the last arrangement always wins.
            function saveOrder() {
                const order = currentOrder();
                status.textContent = 'جارٍ الحفظ…';
                saving = saving.then(async () => {
                    try {
                        const response = await fetch(@json(route('categories.reorder', absolute: false)), {
                            method: 'POST',
                            headers: {
                                'Content-Type': 'application/json',
                                'Accept': 'application/json',
                                'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').content,
                            },
                            body: JSON.stringify({ order }),
                        });
                        if (!response.ok || response.redirected) throw new Error();
                        status.textContent = 'تم حفظ الترتيب ✓';
                    } catch {
                        status.textContent = 'تعذّر حفظ الترتيب، حدّث الصفحة وحاول مجدداً';
                    }
                });
            }

            list.addEventListener('keydown', event => {
                const handle = event.target.closest('.drag-handle');
                if (!handle || !['ArrowUp', 'ArrowDown'].includes(event.key)) return;
                event.preventDefault();
                const card = handle.closest('[data-id]');
                const sibling = event.key === 'ArrowUp' ? card.previousElementSibling : card.nextElementSibling;
                if (!sibling) return;
                event.key === 'ArrowUp' ? sibling.before(card) : sibling.after(card);
                handle.focus();
                saveOrder();
            });

            if (window.Sortable) {
                Sortable.create(list, {
                    handle: '.drag-handle',
                    ghostClass: 'drag-ghost',
                    animation: 150,
                    forceFallback: true,
                    scrollSensitivity: 100,
                    onEnd: event => event.oldIndex !== event.newIndex && saveOrder(),
                });
            }
        })();
    </script>
@endpush
