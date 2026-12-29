<?php

namespace App\Models;

use App\Models\Concerns\BelongsToRestaurant;
use Illuminate\Database\Eloquent\Model;

class MenuSpace extends Model
{
    use BelongsToRestaurant;

    public $incrementing = false;

    protected $keyType = 'string';

    protected $fillable = ['id', 'restaurant_id', 'name', 'type', 'display_order'];

    public function categories()
    {
        return $this->hasMany(Category::class);
    }
}
