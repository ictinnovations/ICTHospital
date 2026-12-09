<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The double-booking check reads a doctor's appointments by start time under a
 * lock. Without an index on (doctor, s_time) that read scans, and locks, every
 * appointment the doctor has ever had.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasIndex('appointment', 'appointment_doctor_s_time_index')) {
            Schema::table('appointment', function (Blueprint $table) {
                $table->index(['doctor', 's_time'], 'appointment_doctor_s_time_index');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasIndex('appointment', 'appointment_doctor_s_time_index')) {
            Schema::table('appointment', function (Blueprint $table) {
                $table->dropIndex('appointment_doctor_s_time_index');
            });
        }
    }
};
