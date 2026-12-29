<?php

namespace Tests\Feature;

use App\Models\MenuItem;
use App\Models\Restaurant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class MenuItemUpdateTest extends TestCase
{
    use RefreshDatabase;

    private function dishOfAManager(array $attributes = []): MenuItem
    {
        $restaurant = Restaurant::factory()->create();

        Sanctum::actingAs(User::factory()->create([
            'restaurant_id' => $restaurant->id,
            'role' => 'manager',
        ]));

        return MenuItem::factory()->create(array_merge(
            ['restaurant_id' => $restaurant->id, 'name' => 'Ancien nom', 'price' => 1000],
            $attributes
        ));
    }

    public function test_the_name_and_price_of_a_dish_can_be_changed(): void
    {
        $item = $this->dishOfAManager();

        $this->putJson("/api/menu/{$item->id}", ['name' => 'Nouveau nom', 'price' => 2500])
            ->assertOk()
            ->assertJsonPath('name', 'Nouveau nom')
            ->assertJsonPath('price', 2500);
    }

    public function test_a_new_image_replaces_the_old_one(): void
    {
        Storage::fake('public');
        Storage::disk('public')->put('menu-items/ancienne.jpg', 'x');
        $item = $this->dishOfAManager(['image' => 'menu-items/ancienne.jpg']);

        // Un fichier s'envoie en POST avec _method=PUT
        $this->post("/api/menu/{$item->id}", [
            '_method' => 'PUT',
            'image' => UploadedFile::fake()->image('nouvelle.jpg'),
        ], ['Accept' => 'application/json'])->assertOk();

        $newPath = $item->fresh()->image;

        $this->assertNotSame('menu-items/ancienne.jpg', $newPath);
        Storage::disk('public')->assertExists($newPath);
        Storage::disk('public')->assertMissing('menu-items/ancienne.jpg');
    }

    public function test_an_empty_name_or_a_negative_price_is_refused(): void
    {
        $item = $this->dishOfAManager();

        $this->putJson("/api/menu/{$item->id}", ['name' => '', 'price' => -5])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['name', 'price']);

        $this->assertSame('Ancien nom', $item->fresh()->name);
    }
}
