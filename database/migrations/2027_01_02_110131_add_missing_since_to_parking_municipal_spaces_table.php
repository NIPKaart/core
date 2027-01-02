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
        Schema::table('parking_municipal_spaces', function (Blueprint $table) {
            $table->timestampTz('missing_since', 6)->nullable();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('parking_municipal_spaces', function (Blueprint $table) {
            $table->dropColumn('missing_since');
        });
    }
};
