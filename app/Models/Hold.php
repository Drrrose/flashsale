<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Factories\HasFactory;

class Hold extends Model
{
    use HasFactory;

    protected $keyType = 'string';
    public $incrementing = false;

    protected $fillable = ['id', 'product_id', 'qty', 'expires_at', 'token', 'status'];

    protected $casts = [
        'expires_at' => 'datetime',
        'status' => \App\Enums\HoldStatus::class,
    ];
}
