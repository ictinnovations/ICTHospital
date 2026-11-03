<?php

/**
 * ICTHospital dashboard controller.
 *
 * Copyright (c) ICT Innovations <https://www.ictinnovations.com>
 * Part of ICTHospital <https://www.icthospital.com>
 * Licensed under the GNU General Public License v3.0.
 */

namespace App\Http\Controllers;

use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use App\Support\Permissions;

/**
 * Hospital dashboard.
 *
 * Replaces the school dashboard inherited from ICTSchool. Every figure below is
 * read from the hospital schema. Counts are defensive: the tables exist from the
 * migrations but may be empty on a fresh install, and several date columns are
 * still varchar in the legacy schema, so date filtering is done in SQL only where
 * the column format is known to be sortable.
 *
 * Each card is shown only to a role that may open the screen behind it, using the
 * same permission keys as the menu. A doctor without Accounting no longer sees the
 * Finance card, and nobody sees staff numbers without Staff view. Admin sees all.
 * Hidden figures are not computed at all, so they never reach the page.
 */
class DashboardController extends BaseController
{
    /** Dashboard card => permission that opens the screen behind it (the menu uses the same keys). */
    public const CARDS = [
        'patients'      => 'patient_view',
        'appointments'  => 'appointment_view',
        'doctors'       => 'doctor_view',
        'staff'         => 'staff_view',
        'beds'          => 'bed_view',
        'finance'       => 'accounting',
        'prescriptions' => 'prescription_view',
        'lab'           => 'lab_test_view',
        'reports'       => 'diagnostic_report_view',
        'medicines'     => 'medicine_view',
    ];

    public function __construct()
    {
        $this->middleware('auth', ['only' => ['index']]);
    }

    public function index(Request $request)
    {
        $error   = \Session::get('error');
        $success = \Session::get('success');

        $isAdmin = optional(auth()->user())->group === 'Admin';
        $show = [];
        foreach (self::CARDS as $card => $permission) {
            $show[$card] = $isAdmin || Permissions::allows($permission);
        }

        // Defaults for anything this role does not see.
        $totalPatients = $totalDoctors = $totalNurses = $totalStaff = 0;
        $totalBeds = $occupiedBeds = $freeBeds = $occupancy = 0;
        $totalAppointments = $pendingAppointments = 0;
        $totalPrescriptions = $totalLabTests = $totalReports = $totalMedicines = 0;
        $income = $expenses = $balance = 0.0;
        $recentPatients = $recentAppointments = collect();

        // ---- headline counts -------------------------------------------------
        if ($show['patients']) {
            $totalPatients = $this->count('patient');
        }
        if ($show['doctors']) {
            $totalDoctors = $this->count('doctor');
        }
        if ($show['staff']) {
            $totalNurses = $this->count('nurse');
            $totalStaff  = $this->count('doctor') + $totalNurses
                         + $this->count('receptionist')
                         + $this->count('pharmacist')
                         + $this->count('laboratorist')
                         + $this->count('accountant');
        }

        // ---- beds ------------------------------------------------------------
        if ($show['beds']) {
            $totalBeds    = $this->count('bed');
            // alloted_bed keeps every stay, discharged ones included; a bed is occupied
            // only while its admission has no discharge time (same rule as the reports).
            $occupiedBeds = Schema::hasTable('alloted_bed')
                ? (int) DB::table('alloted_bed')->whereNull('d_time')->count()
                : 0;
            $freeBeds     = max($totalBeds - $occupiedBeds, 0);
            $occupancy    = $totalBeds > 0 ? round(($occupiedBeds / $totalBeds) * 100) : 0;
        }

        // ---- appointments ----------------------------------------------------
        if ($show['appointments']) {
            $totalAppointments   = $this->count('appointment');
            $pendingAppointments = $this->countWhere('appointment', 'status', 'pending');
        }

        // ---- clinical activity ----------------------------------------------
        if ($show['prescriptions']) {
            $totalPrescriptions = $this->count('prescription');
        }
        if ($show['lab']) {
            $totalLabTests = $this->count('lab');
        }
        if ($show['reports']) {
            $totalReports = $this->count('diagnostic_report');
        }
        if ($show['medicines']) {
            $totalMedicines = $this->count('medicine');
        }

        // ---- money -----------------------------------------------------------
        // Patient payments, plus income and expenses entered in Accounting (the
        // accounting table, type Income / Expence). The legacy expense table has no
        // screen any more but is still counted in case an older install holds data.
        if ($show['finance']) {
            $income   = $this->sum('payment', 'amount_received') + $this->accountingTotal('Income');
            $expenses = $this->sum('expense', 'amount') + $this->accountingTotal('Expence');
            $balance  = $income - $expenses;
        }

        // ---- recent activity -------------------------------------------------
        if ($show['patients']) {
            $recentPatients = $this->latest('patient', ['id', 'name', 'phone', 'sex', 'age', 'add_date']);
        }
        if ($show['appointments']) {
            $recentAppointments = $this->latest('appointment', ['id', 'patient', 'doctor', 'date', 'time_slot', 'status']);
        }

        // appointment.patient and appointment.doctor hold row ids, not names
        $patientNames = $recentAppointments->isEmpty() ? collect()
            : DB::table('patient')->whereIn('id', $recentAppointments->pluck('patient'))->pluck('name', 'id');
        $doctorNames = $recentAppointments->isEmpty() ? collect()
            : DB::table('doctor')->whereIn('id', $recentAppointments->pluck('doctor'))->pluck('name', 'id');

        return view('dashboard', compact(
            'show', 'patientNames', 'doctorNames',
            'error', 'success',
            'totalPatients', 'totalDoctors', 'totalNurses', 'totalStaff',
            'totalBeds', 'occupiedBeds', 'freeBeds', 'occupancy',
            'totalAppointments', 'pendingAppointments',
            'totalPrescriptions', 'totalLabTests', 'totalReports', 'totalMedicines',
            'income', 'expenses', 'balance',
            'recentPatients', 'recentAppointments'
        ));
    }

    // ---- helpers -------------------------------------------------------------

    private function accountingTotal(string $type): float
    {
        if (! Schema::hasTable('accounting')) {
            return 0.0;
        }

        return (float) DB::table('accounting')->where('type', $type)->sum('amount');
    }

    private function count(string $table): int
    {
        return Schema::hasTable($table) ? (int) DB::table($table)->count() : 0;
    }

    private function countWhere(string $table, string $column, string $value): int
    {
        if (! Schema::hasTable($table) || ! Schema::hasColumn($table, $column)) {
            return 0;
        }

        return (int) DB::table($table)->whereRaw('LOWER(' . $column . ') = ?', [$value])->count();
    }

    private function sum(string $table, string $column): float
    {
        if (! Schema::hasTable($table) || ! Schema::hasColumn($table, $column)) {
            return 0.0;
        }

        // legacy money columns are varchar in places, so cast before summing
        return (float) DB::table($table)->sum(DB::raw('CAST(' . $column . ' AS DECIMAL(15,2))'));
    }

    private function latest(string $table, array $columns, int $limit = 5)
    {
        if (! Schema::hasTable($table)) {
            return collect();
        }

        $present = array_values(array_filter($columns, fn ($c) => Schema::hasColumn($table, $c)));
        if (! $present) {
            return collect();
        }

        return DB::table($table)->select($present)->orderByDesc('id')->limit($limit)->get();
    }
}
