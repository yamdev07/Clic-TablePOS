<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

class CashRegister extends Model
{
    use HasFactory;

    public $incrementing = false;

    protected $keyType = 'string';

    protected $fillable = [
        'id', 'restaurant_id', 'name', 'code', 'location', 'is_active',
    ];

    protected $casts = [
        'is_active' => 'boolean',
    ];

    protected static function boot()
    {
        parent::boot();

        static::creating(function ($register) {
            if (empty($register->id)) {
                $register->id = (string) Str::uuid();
            }
            if (empty($register->code)) {
                $register->code = static::nextCode((string) $register->restaurant_id);
            }
        });
    }

    /** CAISSE-01, CAISSE-02… : séquence propre à chaque restaurant. */
    public static function nextCode(string $restaurantId): string
    {
        $max = static::where('restaurant_id', $restaurantId)
            ->pluck('code')
            ->map(fn ($code) => (int) preg_replace('/\D/', '', (string) $code))
            ->max() ?? 0;

        return sprintf('CAISSE-%02d', $max + 1);
    }

    public function restaurant()
    {
        return $this->belongsTo(Restaurant::class);
    }

    public function sessions()
    {
        return $this->hasMany(CashSession::class);
    }

    public function openSession()
    {
        return $this->hasOne(CashSession::class)->where('status', 'open');
    }
}
