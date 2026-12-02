<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Imported round history (e.g. pasted from a game's history strip) has an order but no real
     * times. Such streams only run order-based experiments; clock-based ones are not applicable.
     */
    public function up(): void
    {
        Schema::table('streams', function (Blueprint $table) {
            $table->boolean('order_only')->default(false)->after('coverage_gap_seconds');
            $table->string('import_label', 120)->nullable()->after('order_only');
        });

        Schema::table('rounds', function (Blueprint $table) {
            $table->boolean('time_estimated')->default(false)->after('duration_ms');
        });
    }

    public function down(): void
    {
        Schema::table('rounds', function (Blueprint $table) {
            $table->dropColumn('time_estimated');
        });

        Schema::table('streams', function (Blueprint $table) {
            $table->dropColumn(['order_only', 'import_label']);
        });
    }
};
