<?php

namespace App\Events;

use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

/** La caisse doit se recharger : demande d'encaissement créée, annulée, validée, ou paiement enregistré. */
class CashUpdated implements ShouldBroadcastNow
{
    use Dispatchable, InteractsWithSockets, SerializesModels;

    public function __construct(public string $restaurantId, public string $reason) {}

    public static function notify(string $restaurantId, string $reason): void
    {
        try {
            broadcast(new self($restaurantId, $reason))->toOthers();
        } catch (\Throwable) {
            // Reverb indisponible : l'écran se met à jour par rechargement
        }
    }

    public function broadcastOn(): array
    {
        return [new PrivateChannel('restaurant.'.$this->restaurantId)];
    }

    public function broadcastAs(): string
    {
        return 'cash.updated';
    }

    public function broadcastWith(): array
    {
        return ['reason' => $this->reason];
    }
}
