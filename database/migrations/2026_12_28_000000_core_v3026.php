<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     *
     * The day that a recurring template planned something for. Its own date can
     * be changed later, and the daily check would create it a second time.
     *
     * @return void
     */
    public function up()
    {
        foreach (['documents' => 'issued_at', 'transactions' => 'paid_at'] as $table_name => $date_field) {
            Schema::table($table_name, function (Blueprint $table) {
                $table->dateTime('scheduled_at')->nullable()->after('parent_id');
            });

            // The planned day of what exists already isn't known, its date has to do
            DB::table($table_name)->where('parent_id', '<>', 0)->update(['scheduled_at' => DB::raw($date_field)]);
        }
    }

    /**
     * Reverse the migrations.
     *
     * @return void
     */
    public function down()
    {
        foreach (['documents', 'transactions'] as $table_name) {
            Schema::table($table_name, function (Blueprint $table) {
                $table->dropColumn('scheduled_at');
            });
        }
    }
};
