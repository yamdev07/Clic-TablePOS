<?php

namespace App\Models;

use App\Models\Concerns\BelongsToRestaurant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

class StockRecipeLine extends Model
{
    use BelongsToRestaurant;

    public $incrementing = false;

    protected $keyType = 'string';

    protected $fillable = ['id', 'restaurant_id', 'menu_item_id', 'stock_ingredient_id', 'quantity'];

    protected $casts = [
        'quantity' => 'float',
    ];

    protected static function booted(): void
    {
        static::creating(function (self $line) {
            if (empty($line->id)) {
                $line->id = (string) Str::uuid();
            }
        });
    }

    public function ingredient()
    {
        return $this->belongsTo(StockIngredient::class, 'stock_ingredient_id');
    }

    public function menuItem()
    {
        return $this->belongsTo(MenuItem::class);
    }
}
