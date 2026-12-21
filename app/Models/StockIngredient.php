<?php

namespace App\Models;

use App\Models\Concerns\BelongsToRestaurant;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Str;

class StockIngredient extends Model
{
    use BelongsToRestaurant, HasFactory, SoftDeletes;

    public const UNITS = ['kg', 'g', 'L', 'cl', 'ml', 'pièce', 'bouteille', 'sachet', 'carton'];

    public $incrementing = false;

    protected $keyType = 'string';

    protected $fillable = [
        'id', 'restaurant_id', 'name', 'category', 'unit', 'quantity', 'min_threshold',
        'preferred_supplier', 'last_restocked_at',
    ];

    protected $casts = [
        'quantity' => 'float',
        'min_threshold' => 'float',
        'last_restocked_at' => 'datetime',
    ];

    protected $hidden = ['restaurant_id', 'deleted_at'];

    protected $appends = ['status'];

    protected static function booted(): void
    {
        static::creating(function (self $ingredient) {
            if (empty($ingredient->id)) {
                $ingredient->id = (string) Str::uuid();
            }
        });
    }

    /** out = épuisé, low = à ou sous le seuil d'alerte, ok = suffisant. */
    public function getStatusAttribute(): string
    {
        $quantity = round((float) $this->quantity, 3);

        if ($quantity <= 0) {
            return 'out';
        }

        return $quantity <= round((float) $this->min_threshold, 3) ? 'low' : 'ok';
    }

    public function restaurant()
    {
        return $this->belongsTo(Restaurant::class);
    }

    public function movements()
    {
        return $this->hasMany(StockMovement::class);
    }
}
