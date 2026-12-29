<?php

// app/Category.php

namespace App\Models;

use App\Models\Concerns\BelongsToRestaurant;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Category extends Model
{
    use BelongsToRestaurant, HasFactory;

    public $incrementing = false;

    protected $keyType = 'string';

    protected $fillable = [
              'id', 'restaurant_id', 'menu_space_id', 'name', 'slug', 'icon', 'color', 'display_order', 'is_active',
    ];

    public function restaurant()
    {
        return $this->belongsTo(Restaurant::class);
    }

    public function menuItems()
    {
        return $this->hasMany(MenuItem::class);
    }
}
