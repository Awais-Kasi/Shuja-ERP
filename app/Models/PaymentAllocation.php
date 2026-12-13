<?php

namespace App\Models;

use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphTo;

class PaymentAllocation extends Model
{
    use BelongsToCompany;

    protected $fillable = [
        'company_id', 'payment_id', 'allocatable_type', 'allocatable_id', 'amount', 'via_advance',
    ];

    protected function casts(): array
    {
        return [
            'amount' => 'decimal:4',
            'via_advance' => 'boolean',
        ];
    }

    public function payment(): BelongsTo
    {
        return $this->belongsTo(Payment::class);
    }

    public function allocatable(): MorphTo
    {
        return $this->morphTo();
    }
}
