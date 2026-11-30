<?php

namespace App\Models;

use App\Models\Concerns\HasBusinessCode;
use Illuminate\Database\Eloquent\Model;

class Employee extends Model
{
    use HasBusinessCode;

    public const STATUS_ACTIVE = 'ACTIVE';

    public const STATUS_RESIGNED = 'RESIGNED';

    public const STATUS_TERMINATED = 'TERMINATED';

    public const STATUSES = [
        self::STATUS_ACTIVE,
        self::STATUS_RESIGNED,
        self::STATUS_TERMINATED,
    ];

    protected $fillable = [
        'user_id', 'employee_code', 'name', 'phone', 'email',
        'designation', 'designation_id', 'joining_date', 'employment_status', 'notes',
        'created_by', 'updated_by',
    ];

    protected function casts(): array
    {
        return [
            'joining_date' => 'date',
        ];
    }

    protected function businessCodeColumn(): string
    {
        return 'employee_code';
    }

    protected function businessCodePrefix(): string
    {
        return (string) config('identification.master.prefixes.employee');
    }

    public function user()
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function designationMaster()
    {
        return $this->belongsTo(Designation::class, 'designation_id');
    }

    public function statusHistories()
    {
        return $this->hasMany(EmployeeStatusHistory::class, 'employee_id');
    }

    public function creator()
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function updater()
    {
        return $this->belongsTo(User::class, 'updated_by');
    }
}
