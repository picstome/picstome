<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('gallery_archives', function (Blueprint $table) {
            $table->json('selection')->nullable()->after('variant');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        // Filtered archive rows cannot be rebuilt without their criteria once
        // the column is gone, so drop them before the schema rollback. Whole
        // gallery and favorites archives remain usable.
        DB::table('gallery_archives')->where('variant', 'selection')->delete();

        Schema::table('gallery_archives', function (Blueprint $table) {
            $table->dropColumn('selection');
        });
    }
};
