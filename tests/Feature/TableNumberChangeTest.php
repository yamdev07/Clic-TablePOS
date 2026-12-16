<?php

namespace Tests\Feature;

use App\Models\Restaurant;
use App\Models\Table;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class TableNumberChangeTest extends TestCase
{
    use RefreshDatabase;

    private Restaurant $restaurant;

    protected function setUp(): void
    {
        parent::setUp();

        $this->restaurant = Restaurant::factory()->create();
    }

    private function actAs(string $role): void
    {
        Sanctum::actingAs(User::factory()->create([
            'restaurant_id' => $this->restaurant->id,
            'role' => $role,
        ]));
    }

    private function makeTable(string $number, string $space = 'Salle principale', ?Restaurant $restaurant = null): Table
    {
        return Table::create([
            'id' => (string) Str::uuid(),
            'restaurant_id' => ($restaurant ?? $this->restaurant)->id,
            'number' => $number,
            'space' => $space,
            'capacity' => 4,
            'status' => 'free',
            'qr_code' => 'https://example.com/'.Str::random(8),
        ]);
    }

    public function test_admin_and_manager_can_change_a_table_number(): void
    {
        foreach (['admin' => '10', 'manager' => '11'] as $role => $new) {
            $this->actAs($role);
           $table = $this->makeTable((string) random_int(500, 900));

            $this->putJson("/api/tables/{$table->id}", ['number' => $new])->assertOk();

            $this->assertSame($new, $table->fresh()->number, $role);
        }
    }

    public function test_waiter_and_cashier_cannot_change_a_table_number(): void
    {
        foreach (['waiter', 'cashier'] as $role) {
            $this->actAs($role);
            $table = $this->makeTable((string) random_int(100, 400));
            $before = $table->number;

            $this->putJson("/api/tables/{$table->id}", ['number' => '999'])->assertForbidden();

            $this->assertSame($before, $table->fresh()->number, $role);
        }
    }

    public function test_invalid_formats_are_refused_with_a_french_message(): void
    {
        $this->actAs('admin');
        $table = $this->makeTable('5');

        foreach (['0', '1000', '04', 'A1', '-3', '1.5', 'K-1'] as $bad) {
            $this->putJson("/api/tables/{$table->id}", ['number' => $bad])
                ->assertStatus(422)
                ->assertJsonPath('errors.number.0', 'Le numéro doit être un nombre entier de 1 à 999.');
        }

        $this->assertSame('5', $table->fresh()->number);
    }

    public function test_a_json_integer_is_refused_the_number_must_be_sent_as_text(): void
    {
        $this->actAs('admin');
        $table = $this->makeTable('5');

        $this->putJson("/api/tables/{$table->id}", ['number' => 8])->assertStatus(422);

        $this->assertSame('5', $table->fresh()->number);
    }

    public function test_a_number_already_used_in_the_same_space_is_refused(): void
    {
        $this->actAs('admin');
        $this->makeTable('1', 'Terrasse');
        $second = $this->makeTable('2', 'Terrasse');

        $this->putJson("/api/tables/{$second->id}", ['number' => '1'])
            ->assertStatus(422)
            ->assertJsonPath('errors.number.0', 'Ce numéro est déjà utilisé par une autre table de cet espace.');

        $this->assertSame('2', $second->fresh()->number);
    }

    public function test_the_same_number_is_allowed_in_another_space(): void
    {
        $this->actAs('admin');
        $this->makeTable('1', 'Terrasse');
        $inside = $this->makeTable('2', 'Salle principale');

        $this->putJson("/api/tables/{$inside->id}", ['number' => '1'])->assertOk();

        $this->assertSame('1', $inside->fresh()->number);
    }

    public function test_the_number_of_an_archived_table_can_be_reused(): void
    {
        $this->actAs('admin');
        $old = $this->makeTable('3');
        $old->delete();
        $other = $this->makeTable('4');

        $this->putJson("/api/tables/{$other->id}", ['number' => '3'])->assertOk();

        $this->assertSame('3', $other->fresh()->number);
    }

    public function test_a_table_of_another_restaurant_cannot_be_renumbered(): void
    {
        $this->actAs('admin');
        $foreign = $this->makeTable('9', 'Salle principale', Restaurant::factory()->create());

        $this->putJson("/api/tables/{$foreign->id}", ['number' => '12'])->assertNotFound();

        $this->assertSame('9', $foreign->fresh()->number);
    }
}
