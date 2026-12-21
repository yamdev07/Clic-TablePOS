<?php

namespace App\Models;

use App\Models\Concerns\BelongsToRestaurant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

class StockMovement extends Model
{
    use BelongsToRestaurant;

    public const TYPE_RESTOCK = 'restock';

    public const TYPE_KITCHEN = 'kitchen';

    public const TYPE_ADJUSTMENT = 'adjustment';

    public const ADJUSTMENT_REASONS = ['Perte / Gaspillage', 'Casse', 'Péremption', 'Correction inventaire', 'Autre'];

    public $incrementing = false;

    protected $keyType = 'string';

    protected $fillable = [
        'id', 'restaurant_id', 'stock_ingredient_id', 'ingredient_name', 'unit', 'type',
        'delta', 'quantity_before', 'quantity_after', 'order_id', 'order_number',
        'adjustment_reason', 'supplier', 'note', 'user_id', 'performed_by',
        'performed_by_role', 'movement_date',
    ];

    protected $casts = [
        'delta' => 'float',
        'quantity_before' => 'float',
        'quantity_after' => 'float',
        'movement_date' => 'date:Y-m-d',
    ];

    protected $hidden = ['restaurant_id'];

    protected static function booted(): void
    {
        static::creating(function (self $movement) {
            if (empty($movement->id)) {
                $movement->id = (string) Str::uuid();
            }
        });
    }

    public function ingredient()
    {
        return $this->belongsTo(StockIngredient::class, 'stock_ingredient_id')->withTrashed();
    }
}
