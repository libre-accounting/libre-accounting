<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     *
     * The discount on a whole document as it was entered, since its total only
     * has the resulting amount. Empty on a document without a discount and on
     * those saved before this (see Document::getEnteredDiscount()).
     *
     * @return void
     */
    public function up()
    {
        Schema::table('documents', function (Blueprint $table) {
            $table->string('discount_type', 20)->nullable()->after('language');
            $table->double('discount_rate', 15, 4)->nullable()->after('discount_type');
        });
    }

    /**
     * Reverse the migrations.
     *
     * @return void
     */
    public function down()
    {
        Schema::table('documents', function (Blueprint $table) {
            $table->dropColumn(['discount_type', 'discount_rate']);
        });
    }
};
