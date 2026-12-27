<?php

use App\Models\Budget;
use App\Models\Category;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

test('the saved order is used by every list and new categories go last', function () {
    $this->withSession(['otp_verified' => true, 'otp_expires_at' => now()->addDay()]);
    [$a, $b, $c] = collect(['aaa', 'bbb', 'ccc'])->map(function ($name, $index) {
        $category = Category::create(['name' => $name, 'icon' => 'x', 'color' => '#000000', 'sort_order' => $index + 1]);
        Budget::create(['category_id' => $category->id, 'monthly_amount' => 100]);

        return $category->id;
    })->all();

    $this->postJson(route('categories.reorder'), ['order' => [$c, $a, $b]])->assertOk();
    $this->post(route('categories.store'), ['name' => 'ddd', 'icon' => 'x', 'color' => '#000000', 'monthly_amount' => 50]);

    foreach (['categories.index', 'transactions.create', 'dashboard', 'summary.index'] as $page) {
        $this->get(route($page))->assertOk()->assertSeeInOrder(['ccc', 'aaa', 'bbb', 'ddd']);
    }

    $this->postJson(route('categories.reorder'), ['order' => [$a, $a]])->assertUnprocessable();
    $this->postJson(route('categories.reorder'), ['order' => [999]])->assertUnprocessable();
    expect(Category::ordered()->pluck('name')->all())->toBe(['ccc', 'aaa', 'bbb', 'ddd']);
});
