<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Patient numbers used to come from MAX(patient_id) + 1, so deleting the newest
 * patient handed their number to the next registration. A counter that only moves
 * forward never reissues one. It starts from the highest number already issued.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('id_counter')) {
            Schema::create('id_counter', function (Blueprint $table) {
                $table->string('name', 40)->primary();
                $table->unsignedBigInteger('value')->default(0);
            });
        }

        $highest = (int) DB::table('patient')
            ->selectRaw('MAX(CAST(patient_id AS UNSIGNED)) AS n')
            ->value('n');

        DB::table('id_counter')->insertOrIgnore(['name' => 'patient', 'value' => $highest]);
    }

    public function down(): void
    {
        Schema::dropIfExists('id_counter');
    }
};
