<?php

namespace Tests\Feature;

use App\Models\CollectionRequest;
use App\Models\Order;
use App\Models\Payment;
use App\Models\Restaurant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\CashFixtures;
use Tests\TestCase;

class CashSessionAttachTest extends TestCase
{
    use CashFixtures, RefreshDatabase;

    private function requestCollection(User $waiter, Order $order, string $method = 'cash'): string
    {
        Sanctum::actingAs($waiter);

        return $this->postJson('/api/collection-requests', [
            'order_ids' => [$order->id],
            'method' => $method,
        ])->assertCreated()->json('id');
    }

    private function validateAs(User $user, string $requestId)
    {
        Sanctum::actingAs($user);

        return $this->postJson("/api/collection-requests/{$requestId}/validate", ['receipt_confirmed' => true]);
    }

    private function setup5(): array
    {
        $r = $this->makeRestaurant();

        return [$r, $this->makeUser($r, 'waiter'), $this->makeUser($r, 'cashier', 'Marie'), $this->makeUser($r, 'manager', 'Paul')];
    }

    public function test_validated_cash_goes_to_the_only_open_session(): void
    {
        [$r, $waiter, $cashier, $manager] = $this->setup5();
        $session = $this->openSessionFor($this->makeRegister($r), $cashier);
        $order = $this->makeServedOrder($r, $waiter, 5000);

        $id = $this->requestCollection($waiter, $order);
        $this->validateAs($manager, $id)->assertOk();

        $this->assertSame($session->id, Payment::where('order_id', $order->id)->value('cash_session_id'));
    }

    public function test_validated_cash_prefers_the_session_opened_by_the_validator(): void
    {
        [$r, $waiter, $cashier, $manager] = $this->setup5();
        $this->openSessionFor($this->makeRegister($r, 'A'), $manager);
        $mine = $this->openSessionFor($this->makeRegister($r, 'B'), $cashier);
        $order = $this->makeServedOrder($r, $waiter, 5000);

        $id = $this->requestCollection($waiter, $order);
        $this->validateAs($cashier, $id)->assertOk();

        $this->assertSame($mine->id, Payment::where('order_id', $order->id)->value('cash_session_id'));
    }

    public function test_ambiguous_sessions_refuse_the_validation(): void
    {
        [$r, $waiter, $cashier] = $this->setup5();
        $admin = $this->makeUser($r, 'admin');
        $this->openSessionFor($this->makeRegister($r, 'A'), $cashier);
        $this->openSessionFor($this->makeRegister($r, 'B'), $this->makeUser($r, 'cashier', 'Autre'));
        $order = $this->makeServedOrder($r, $waiter, 5000);

        $id = $this->requestCollection($waiter, $order);
        $this->validateAs($admin, $id)->assertStatus(422);

        $this->assertSame(0, Payment::count());
        $this->assertSame('pending', CollectionRequest::find($id)->status);
    }

    public function test_no_open_session_is_refused_only_when_required(): void
    {
        [$r, $waiter, $cashier] = $this->setup5();
        $this->makeRegister($r);
        $order = $this->makeServedOrder($r, $waiter, 5000);
        $id = $this->requestCollection($waiter, $order);

        config(['cash.require_open_session' => true]);
        $this->validateAs($cashier, $id)->assertStatus(422);
        $this->assertSame(0, Payment::count());

        config(['cash.require_open_session' => false]);
        $this->validateAs($cashier, $id)->assertOk();
        $this->assertNull(Payment::where('order_id', $order->id)->value('cash_session_id'));
    }

    public function test_card_payment_is_never_attached_to_a_cash_session(): void
    {
        [$r, $waiter, $cashier] = $this->setup5();
        $this->openSessionFor($this->makeRegister($r), $cashier);
        $order = $this->makeServedOrder($r, $waiter, 5000);

        $id = $this->requestCollection($waiter, $order, 'card');
        $this->validateAs($cashier, $id)->assertOk();

        $this->assertNull(Payment::where('order_id', $order->id)->value('cash_session_id'));
    }

    public function test_direct_cash_payment_uses_the_same_rule(): void
    {
        [$r, $waiter, $cashier, $manager] = $this->setup5();
        $this->openSessionFor($this->makeRegister($r, 'A'), $cashier);
        $this->openSessionFor($this->makeRegister($r, 'B'), $this->makeUser($r, 'cashier', 'Autre'));
        $order = $this->makeServedOrder($r, $waiter, 5000);
        $payload = ['amount' => 5000, 'method' => 'cash', 'receipt_confirmed' => true];

        // Le gérant n'a ouvert aucune des deux : ambigu
        Sanctum::actingAs($manager);
        $this->postJson("/api/orders/{$order->id}/payments", $payload)->assertStatus(422);

        // La caissière a ouvert la sienne : rattaché à celle-là
        Sanctum::actingAs($cashier);
        $this->postJson("/api/orders/{$order->id}/payments", $payload)->assertCreated();
        $this->assertNotNull(Payment::where('order_id', $order->id)->value('cash_session_id'));
    }
}
