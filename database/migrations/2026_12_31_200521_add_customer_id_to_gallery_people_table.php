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
        Schema::table('gallery_people', function (Blueprint $table) {
            $table->foreignId('customer_id')
                ->nullable()
                ->after('name')
                ->constrained('customers')
                ->nullOnDelete();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('gallery_people', function (Blueprint $table) {
            $table->dropConstrainedForeignId('customer_id');
        });
    }
};
