<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Factories\HasFactory;

class WebhookEvent extends Model
{
    use HasFactory;

    protected $fillable = ['idempotency_key', 'payload', 'processed_at', 'response_code', 'response_body'];

    protected $casts = [
        'payload' => 'array',
        'processed_at' => 'datetime',
    ];
}

