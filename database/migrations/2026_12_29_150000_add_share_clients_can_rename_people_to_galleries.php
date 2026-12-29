<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Per-gallery switch: when enabled, visitors on the shared gallery can
     * rename people from the People tab. Merging and deleting stay owner-only.
     */
    public function up(): void
    {
        Schema::table('galleries', function (Blueprint $table) {
            $table->boolean('share_clients_can_rename_people')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('galleries', function (Blueprint $table) {
            $table->dropColumn('share_clients_can_rename_people');
        });
    }
};
