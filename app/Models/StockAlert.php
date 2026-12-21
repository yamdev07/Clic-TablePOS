<?php

namespace App\Models;

use App\Models\Concerns\BelongsToRestaurant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

class StockAlert extends Model
{
    use BelongsToRestaurant;

    public $incrementing = false;

    protected $keyType = 'string';

    protected $fillable = [
        'id', 'restaurant_id', 'stock_ingredient_id', 'status', 'remaining_quantity',
        'min_threshold', 'is_read', 'resolved_at',
    ];

    protected $casts = [
        'remaining_quantity' => 'float',
        'min_threshold' => 'float',
        'is_read' => 'boolean',
        'resolved_at' => 'datetime',
    ];

    protected $hidden = ['restaurant_id'];

    protected static function booted(): void
    {
        static::creating(function (self $alert) {
            if (empty($alert->id)) {
                $alert->id = (string) Str::uuid();
            }
        });
    }

    public function ingredient()
    {
        return $this->belongsTo(StockIngredient::class, 'stock_ingredient_id')->withTrashed();
    }
}
