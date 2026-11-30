<?php

namespace App\Models;

use Carbon\Carbon;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

class CashSession extends Model
{
    use HasFactory;

    public $incrementing = false;

    protected $keyType = 'string';

    protected $fillable = [
        'id', 'cash_register_id', 'code', 'status', 'opening_balance', 'opened_by', 'opened_at',
        'opening_note', 'closing_note',
        'expected_balance', 'closing_balance', 'difference', 'report_snapshot', 'closed_by', 'closed_at',
    ];

    protected $casts = [
        'opening_balance' => 'integer',
        'expected_balance' => 'integer',
        'closing_balance' => 'integer',
        'report_snapshot' => 'array',
        'difference' => 'integer',
        'opened_at' => 'datetime',
        'closed_at' => 'datetime',
    ];

    protected static function boot()
    {
        parent::boot();

        static::creating(function ($session) {
            if (empty($session->id)) {
                $session->id = (string) Str::uuid();
            }
            if (empty($session->code)) {
                $session->code = static::nextCode((string) $session->cash_register_id);
            }
        });
    }

    /** SC-AAAAMMJJ-NNN : séquence par restaurant et par jour (jour du restaurant, Africa/Porto-Novo). */
    public static function nextCode(string $registerId): string
    {
        $restaurantId = CashRegister::whereKey($registerId)->value('restaurant_id');
        $prefix = 'SC-'.Carbon::now('Africa/Porto-Novo')->format('Ymd').'-';

        $max = static::whereHas('cashRegister', fn ($q) => $q->where('restaurant_id', $restaurantId))
            ->where('code', 'like', $prefix.'%')
            ->pluck('code')
            ->map(fn ($code) => (int) substr((string) $code, strlen($prefix)))
            ->max() ?? 0;

        return $prefix.str_pad((string) ($max + 1), 3, '0', STR_PAD_LEFT);
    }

    public function cashRegister()
    {
        return $this->belongsTo(CashRegister::class);
    }

    public function opener()
    {
        return $this->belongsTo(User::class, 'opened_by');
    }

    public function closer()
    {
        return $this->belongsTo(User::class, 'closed_by');
    }

    public function payments()
    {
        return $this->hasMany(Payment::class);
    }

    public function isOpen(): bool
    {
        return $this->status === 'open';
    }

    public function movements()
    {
        return $this->hasMany(CashMovement::class);
    }

    /** Chiffres de la session : espèces encaissées, apports, retraits et solde théorique. */
    public function totals(): array
    {
        $cash = (int) $this->payments()->where('method', 'cash')->where('status', 'completed')->sum('amount');
        $in = (int) $this->movements()->where('type', 'in')->sum('amount');
        $out = (int) $this->movements()->where('type', 'out')->sum('amount');

        return [
            'cash_collected' => $cash,
            'movements_in' => $in,
            'movements_out' => $out,
            'expected_balance' => (int) $this->opening_balance + $cash + $in - $out,
        ];
    }

    /**
     * Calcule le solde théorique d'une session.
     * = opening_balance + paiements cash completed + mouvements in - mouvements out.
     */
    public function expectedBalance(): int
    {
        $cashCollected = $this->payments()
            ->where('method', 'cash')
            ->where('status', 'completed')
            ->sum('amount');

        $in = $this->movements()->where('type', 'in')->sum('amount');
        $out = $this->movements()->where('type', 'out')->sum('amount');

        return (int) ($this->opening_balance + $cashCollected + $in - $out);
    }
}
