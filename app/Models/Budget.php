<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Budget extends Model
{
    use HasFactory;

    protected $fillable = [
        'ledger_id',
        'category_id',
        'month',
        'scope_key',
        'amount',
        'alert_threshold',
        'created_by',
    ];

    protected $casts = [
        'amount' => 'float',
        'alert_threshold' => 'integer',
    ];

    public function ledger()
    {
        return $this->belongsTo(Ledger::class);
    }

    public function category()
    {
        return $this->belongsTo(Category::class);
    }

    public function creator()
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
