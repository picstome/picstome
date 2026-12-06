<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Marks galleries whose expiration date was set by a subscription downgrade
 * (instead of the photographer). If the payment succeeds later the date is
 * cleared again, but a date the owner chose is never touched.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('galleries', function (Blueprint $table) {
            $table->boolean('expiration_set_by_billing')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('galleries', function (Blueprint $table) {
            $table->dropColumn('expiration_set_by_billing');
        });
    }
};
