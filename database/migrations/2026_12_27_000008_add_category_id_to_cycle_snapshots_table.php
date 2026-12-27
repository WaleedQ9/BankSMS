<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('cycle_snapshots', function (Blueprint $table) {
            $table->foreignId('category_id')->nullable()->after('cycle_id')->constrained('categories')->nullOnDelete();
        });

        // Match by name, then by icon and color for categories renamed since. Compared in PHP
        // because MySQL collations can treat different emoji as equal.
        $categories = DB::table('categories')->get();
        foreach (DB::table('cycle_snapshots')->where('category_name', '!=', '__summary__')->get() as $row) {
            $category = $categories->first(fn ($c) => $c->name === $row->category_name)
                ?? $categories->first(fn ($c) => $c->icon === $row->category_icon && $c->color === $row->category_color);
            if ($category) {
                DB::table('cycle_snapshots')->where('id', $row->id)->update(['category_id' => $category->id]);
            }
        }
    }

    public function down(): void
    {
        Schema::table('cycle_snapshots', function (Blueprint $table) {
            $table->dropConstrainedForeignId('category_id');
        });
    }
};
