<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class RecurringRule extends Model
{
    use HasFactory;

    protected $fillable = [
        'ledger_id',
        'created_by',
        'account_id',
        'category_id',
        'title',
        'type',
        'amount',
        'frequency',
        'day_of_week',
        'day_of_month',
        'month_of_year',
        'start_date',
        'end_date',
        'note',
        'is_active',
        'last_run_at',
    ];

    protected $casts = [
        'amount' => 'float',
        'day_of_week' => 'integer',
        'day_of_month' => 'integer',
        'month_of_year' => 'integer',
        'start_date' => 'date:Y-m-d',
        'end_date' => 'date:Y-m-d',
        'is_active' => 'boolean',
        'last_run_at' => 'datetime',
    ];

    public function ledger()
    {
        return $this->belongsTo(Ledger::class);
    }

    public function creator()
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function account()
    {
        return $this->belongsTo(Account::class);
    }

    public function category()
    {
        return $this->belongsTo(Category::class);
    }

    public function transactions()
    {
        return $this->hasMany(Transaction::class, 'recurring_rule_id');
    }
}
