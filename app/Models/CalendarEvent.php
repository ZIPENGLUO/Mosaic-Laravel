<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class CalendarEvent extends Model
{
    use HasFactory;

    protected $fillable = [
        'ledger_id',
        'created_by',
        'title',
        'event_date',
        'event_time',
        'amount_hint',
        'status',
        'note',
    ];

    protected $casts = [
        'event_date' => 'date:Y-m-d',
        'amount_hint' => 'float',
    ];

    public function ledger()
    {
        return $this->belongsTo(Ledger::class);
    }

    public function creator()
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
