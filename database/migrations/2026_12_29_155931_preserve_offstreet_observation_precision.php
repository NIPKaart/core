<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('parking_offstreet_spaces', function (Blueprint $table) {
            $table->timestampTz('observed_at', 6)->nullable()->change();
            $table->timestampTz('observation_fetched_at', 6)->nullable()->change();
        });
    }

    public function down(): void
    {
        Schema::table('parking_offstreet_spaces', function (Blueprint $table) {
            $table->timestampTz('observed_at', 0)->nullable()->change();
            $table->timestampTz('observation_fetched_at', 0)->nullable()->change();
        });
    }
};
