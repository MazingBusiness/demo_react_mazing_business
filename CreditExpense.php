<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class CreditExpense extends Model
{
    protected $table = 'credit_expenses';

    protected $fillable = [
        'name',
        'branch_id',
        'amount',
        'attachment',
        'month',
    ];

    protected $casts = [
        'branch_id' => 'integer',
        'amount' => 'decimal:2',
        'month' => 'date',
    ];

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Warehouse::class, 'branch_id');
    }

    public function paidHistories(): HasMany
    {
        return $this->hasMany(ExpensePaidHistory::class, 'expense_id')
            ->where('type', 'credit')
            ->latest('id');
    }
}
