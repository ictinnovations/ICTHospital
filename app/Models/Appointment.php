<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Appointment extends Model
{
    use HasFactory;

    protected $table = 'appointment';
    public $timestamps = false;

    protected $fillable = [
        'patient',
        'doctor',
        'date',
        'time_slot',
        's_time',
        'e_time',
        'remarks',
        'add_date',
        'registration_time',
        's_time_key',
        'status',
        'user',
        'request',
        'b_p',
        'pulse',
        'temprature',
        'weight',
        'token_no',
        'checked_in_at',
        'consult_started_at',
        'checked_out_at',
        'visit_type',
        'payment_id',
        'mode',
        'video_room',
        'branch_id',
    ];

    /** New rows are stamped with the branch the user is working at. */
    protected static function booted()
    {
        static::creating(function ($model) {
            if (empty($model->branch_id) && \Illuminate\Support\Facades\Schema::hasColumn($model->getTable(), 'branch_id')) {
                $model->branch_id = \App\Support\Branch::current();
            }
        });

        // A patient who is at the desk has a token, whichever screen marked them arrived.
        // The appointment form offers "Arrived" directly, which used to skip check in and
        // left the visit in the queue with no token.
        static::saving(function ($model) {
            if (in_array($model->status, ['arrived', 'in consultation'], true) && $model->token_no === null && $model->doctor && $model->date) {
                $model->token_no = static::nextToken($model->doctor, $model->date);
                $model->checked_in_at = $model->checked_in_at ?: now();
            }
        });
    }

    /**
     * Locks the doctor's row until the transaction ends.
     *
     * Every write that books a slot or hands out a token takes this lock first, so
     * two clerks working on the same doctor queue up while other doctors are not
     * held at all. It has to come before any plain read in the transaction. MariaDB
     * refuses a locking read of rows that changed after the transaction's snapshot
     * (error 1020), so a check that reads first and locks later fails with a
     * database error for every clerk but one instead of telling them the slot is gone.
     */
    public static function lockDoctor($doctorId)
    {
        if (is_scalar($doctorId) && (int) $doctorId > 0) {
            Doctor::whereKey((int) $doctorId)->lockForUpdate()->first(['id']);
        }
    }

    /** The next token number for a doctor on a date. Call inside a transaction. */
    public static function nextToken($doctorId, $date)
    {
        static::lockDoctor($doctorId);
        // A string, so the comparison can use the index whether the column is still
        // the legacy varchar or has been converted to an integer.
        $max = static::where('doctor', (string) $doctorId)->whereDate('date', \Carbon\Carbon::parse($date)->toDateString())->lockForUpdate()->max('token_no');

        return ((int) $max) + 1;
    }
}
