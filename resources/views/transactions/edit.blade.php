@extends('layouts.app')

@section('title', 'تعديل عملية')
@section('page-title', 'تعديل عملية')

@section('content')
    <form method="POST" action="{{ route('transactions.update', $transaction) }}">
        @csrf
        @method('PUT')

        <div class="card-main">
            <!-- Amount -->
            <div class="mb-3">
                <label class="form-label">المبلغ</label>
                <input type="number" step="0.01" name="amount" class="form-control" value="{{ old('amount', $transaction->amount) }}" required>
                @error('amount') <div class="text-danger" style="font-size:0.75rem;">{{ $message }}</div> @enderror
            </div>

            <!-- Merchant -->
            <div class="mb-3">
                <label class="form-label">الوصف / التاجر</label>
                <input type="text" name="merchant" class="form-control" value="{{ old('merchant', $transaction->merchant) }}">
            </div>

            <!-- Type -->
            <div class="mb-3">
                <label class="form-label">النوع</label>
                <div class="d-flex gap-2 flex-wrap">
                    @foreach(['purchase' => '🛍 شراء', 'transfer' => '💸 تحويل', 'atm' => '🏧 سحب', 'income' => '💰 دخل'] as $val => $label)
                        <label class="filter-pill {{ old('type', $transaction->type) === $val ? 'active' : '' }}" style="cursor:pointer;">
                            <input type="radio" name="type" value="{{ $val }}" {{ old('type', $transaction->type) === $val ? 'checked' : '' }} style="display:none;" onchange="this.closest('form').querySelectorAll('.filter-pill').forEach(p=>p.classList.remove('active')); this.closest('.filter-pill').classList.add('active');">
                            {{ $label }}
                        </label>
                    @endforeach
                </div>
            </div>

            <!-- Date -->
            <div class="mb-3">
                <label class="form-label">التاريخ</label>
                <input type="datetime-local" name="transaction_date" class="form-control" value="{{ old('transaction_date', $transaction->transaction_date->format('Y-m-d\TH:i')) }}" required>
            </div>
        </div>

        <!-- Category -->
        <div class="section-title mt-3" data-category-section>الفئة</div>
        <div class="card-main" data-category-section>
            <div class="classify-grid">
                <label class="classify-btn {{ !old('category_id', $transaction->category_id) ? 'active' : '' }}" style="cursor:pointer;{{ !old('category_id', $transaction->category_id) ? 'background:var(--accent);border-color:var(--accent);color:#fff;' : '' }}">
                    <input type="radio" name="category_id" value="" {{ !old('category_id', $transaction->category_id) ? 'checked' : '' }} style="display:none;" onchange="document.querySelectorAll('.classify-grid .classify-btn').forEach(b=>{b.classList.remove('active');b.style.background='';b.style.borderColor='';b.style.color='';}); this.closest('.classify-btn').classList.add('active');this.closest('.classify-btn').style.background='var(--accent)';this.closest('.classify-btn').style.borderColor='var(--accent)';this.closest('.classify-btn').style.color='#fff';">
                    📋<br>بدون
                </label>
                @foreach($categories as $cat)
                    <label class="classify-btn {{ old('category_id', $transaction->category_id) == $cat->id ? 'active' : '' }}" style="cursor:pointer;{{ old('category_id', $transaction->category_id) == $cat->id ? 'background:var(--accent);border-color:var(--accent);color:#fff;' : '' }}">
                        <input type="radio" name="category_id" value="{{ $cat->id }}" {{ old('category_id', $transaction->category_id) == $cat->id ? 'checked' : '' }} style="display:none;" onchange="document.querySelectorAll('.classify-grid .classify-btn').forEach(b=>{b.classList.remove('active');b.style.background='';b.style.borderColor='';b.style.color='';}); this.closest('.classify-btn').classList.add('active');this.closest('.classify-btn').style.background='var(--accent)';this.closest('.classify-btn').style.borderColor='var(--accent)';this.closest('.classify-btn').style.color='#fff';">
                        {{ $cat->icon }}<br>{{ $cat->name }}
                    </label>
                @endforeach
            </div>
        </div>

        <button type="submit" class="btn btn-accent w-100 mt-3">حفظ التعديلات</button>
        <a href="{{ route('transactions.index') }}" class="btn btn-outline w-100 mt-2">إلغاء</a>
    </form>

    @if($transaction->type !== 'income')
        <!-- Split -->
        <details class="card-main mt-3" id="splitBox" {{ $errors->split->any() ? 'open' : '' }}>
            <summary style="cursor:pointer;color:var(--accent);font-weight:700;min-height:32px;">✂️ تقسيم العملية على عدة بنود</summary>
            <form method="POST" action="{{ route('transactions.split', $transaction) }}" id="splitForm" class="mt-2">
                @csrf
                <div class="mb-2" style="font-size:0.8rem;color:var(--text-muted);">وزّع {{ number_format($transaction->amount, 2) }} ريال على البنود. يبقى التاريخ والنوع كما هما.</div>
                @if($errors->split->any())
                    <div class="text-danger mb-2" role="alert" style="font-size:0.8rem;">{{ $errors->split->first() }}</div>
                @endif
                <div id="splitParts"></div>
                <div class="d-flex justify-content-between align-items-center mt-2" style="font-size:0.85rem;">
                    <button type="button" id="splitAdd" class="btn btn-outline btn-sm">+ جزء آخر</button>
                    <span id="splitRemaining" role="status" style="font-weight:700;"></span>
                </div>
                <button type="submit" id="splitSubmit" class="btn btn-accent w-100 mt-3" disabled>تقسيم وحفظ</button>
            </form>
        </details>
        <template id="splitRow">
            <div class="d-flex align-items-center gap-2 mb-2" data-part>
                <input type="number" step="0.01" min="0.01" inputmode="decimal" dir="ltr" class="form-control" style="width:110px;flex:none;" placeholder="المبلغ" aria-label="مبلغ الجزء" required>
                <select class="form-select" style="flex:1;min-width:0;" aria-label="بند الجزء" required>
                    <option value="">اختر البند</option>
                    @foreach($categories as $cat)
                        <option value="{{ $cat->id }}">{{ $cat->icon }} {{ $cat->name }}</option>
                    @endforeach
                </select>
                <button type="button" class="btn p-0" style="width:36px;height:44px;flex:none;color:var(--danger);" aria-label="حذف الجزء">✕</button>
            </div>
        </template>
    @endif

    <!-- Delete -->
    <form method="POST" action="{{ route('transactions.destroy', $transaction) }}" class="mt-2">
        @csrf
        @method('DELETE')
        <button type="submit" class="btn w-100" style="background:none;color:var(--danger);font-size:0.85rem;" onclick="return confirm('حذف هذه العملية؟')">حذف العملية</button>
    </form>
@endsection

@push('scripts')
<script>
    function toggleIncomeCategory() {
        const isIncome = document.querySelector('input[name="type"]:checked')?.value === 'income';
        document.querySelectorAll('[data-category-section]').forEach(section => section.style.display = isIncome ? 'none' : '');
    }
    document.querySelectorAll('input[name="type"]').forEach(input => input.addEventListener('change', toggleIncomeCategory));
    toggleIncomeCategory();

    (() => {
        const form = document.getElementById('splitForm');
        if (!form) return;
        const total = Math.round(@json((float) $transaction->amount) * 100);
        const list = document.getElementById('splitParts');
        const addButton = document.getElementById('splitAdd');
        const remainingText = document.getElementById('splitRemaining');
        const cents = input => Math.round((parseFloat(input.value) || 0) * 100);

        function refresh() {
            const rows = [...list.children];
            rows.forEach((row, index) => {
                row.querySelector('input').name = `parts[${index}][amount]`;
                row.querySelector('select').name = `parts[${index}][category_id]`;
                row.querySelector('button').disabled = rows.length <= 2;
            });
            const remaining = total - rows.reduce((sum, row) => sum + cents(row.querySelector('input')), 0);
            const amount = (Math.abs(remaining) / 100).toLocaleString('en-US');
            remainingText.textContent = remaining === 0 ? 'المجموع مطابق ✓' : remaining > 0 ? `المتبقي ${amount}` : `زيادة ${amount}`;
            remainingText.style.color = remaining === 0 ? 'var(--success)' : 'var(--danger)';
            document.getElementById('splitSubmit').disabled = remaining !== 0;
            addButton.disabled = rows.length >= 10;
            return remaining;
        }

        function addPart(part = {}) {
            const row = document.getElementById('splitRow').content.firstElementChild.cloneNode(true);
            row.querySelector('input').value = part.amount ?? '';
            row.querySelector('select').value = part.category_id ?? '';
            list.append(row);
        }

        const previous = Object.values(@json(old('parts', [])) ?? {});
        (previous.length ? previous : [{ category_id: @json($transaction->category_id) }, {}]).forEach(addPart);
        refresh();

        addButton.addEventListener('click', () => {
            const remaining = refresh();
            addPart(remaining > 0 ? { amount: remaining / 100 } : {});
            refresh();
        });
        list.addEventListener('input', refresh);
        list.addEventListener('click', event => {
            const button = event.target.closest('button');
            if (!button) return;
            button.closest('[data-part]').remove();
            refresh();
        });
        form.addEventListener('submit', () => document.getElementById('splitSubmit').disabled = true);
    })();
</script>
@endpush
