<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\CashFixtures;
use Tests\TestCase;

class ReceiptPdfTest extends TestCase
{
    use CashFixtures, RefreshDatabase;

    public function test_a_paid_order_receipt_downloads_as_a4_and_as_ticket(): void
    {
        $r = $this->makeRestaurant(['name' => 'Chez Awa', 'ifu' => '1234567890123']);
        $cashier = $this->makeUser($r, 'cashier');
        $order = $this->makePaidCashOrder($r, $this->makeUser($r, 'waiter'), $cashier);
        Sanctum::actingAs($cashier);

        foreach (['a4', 'ticket'] as $format) {
            $response = $this->get("/api/orders/{$order->id}/receipt.pdf?format={$format}&download=1");

            $response->assertOk();
            $this->assertStringContainsString('application/pdf', $response->headers->get('Content-Type'), $format);
            $this->assertStringStartsWith('%PDF', $response->getContent(), $format);
        }
    }

    public function test_an_unpaid_order_gives_a_preview_pdf_only_with_preview(): void
    {
        $r = $this->makeRestaurant();
        $cashier = $this->makeUser($r, 'cashier');
        $order = $this->makeServedOrder($r, $this->makeUser($r, 'waiter'), 5000);
        Sanctum::actingAs($cashier);

        $this->get("/api/orders/{$order->id}/receipt.pdf")->assertStatus(422);

        $response = $this->get("/api/orders/{$order->id}/receipt.pdf?preview=1&download=1");
        $response->assertOk();
        $this->assertStringStartsWith('%PDF', $response->getContent());
    }

    public function test_the_receipt_pdf_is_refused_to_the_kitchen_and_to_other_restaurants(): void
    {
        $r = $this->makeRestaurant();
        $cashier = $this->makeUser($r, 'cashier');
        $order = $this->makePaidCashOrder($r, $this->makeUser($r, 'waiter'), $cashier);

        Sanctum::actingAs($this->makeUser($r, 'kitchen'));
        $this->get("/api/orders/{$order->id}/receipt.pdf")->assertForbidden();

        Sanctum::actingAs($this->makeUser($this->makeRestaurant(), 'cashier'));
        $this->get("/api/orders/{$order->id}/receipt.pdf")->assertNotFound();
    }
}
