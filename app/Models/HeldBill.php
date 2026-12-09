<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A cart kept on the server until the counter resumes it. Nothing is reserved; resuming prices it afresh. */
#[Fillable(['store_id', 'user_id', 'customer_id', 'label', 'lines'])]
class HeldBill extends Model
{
    protected function casts(): array
    {
        return ['lines' => 'array'];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }
}
