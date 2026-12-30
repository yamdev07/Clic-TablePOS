<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Category;
use App\Models\MenuSpace;
use App\Services\LogService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class MenuSpaceController extends Controller
{
    private const RESTAURANT_CATEGORIES = ['Entrées', 'Plats Principaux', 'Desserts', 'Boissons'];

    private const BAR_CATEGORIES = [
        'Softs & boissons fraîches', 'Jus frais', 'Eaux', 'Bières',
        'Cocktails sans alcool', 'Cocktails classiques', 'Cocktails signature',
        'Apéritifs', 'Gins', 'Vodkas', 'Rhums', 'Tequilas', 'Whiskies',
        'Cognacs & digestifs', 'Liqueurs', 'Shooters', 'Champagnes', 'Boissons chaudes',
    ];

    public function index(Request $request)
    {
        $spaces = MenuSpace::where('restaurant_id', $request->user()->restaurant_id)
            ->with(['categories' => fn ($q) => $q->orderBy('display_order')])
            ->orderBy('display_order')
            ->orderBy('created_at')
            ->get();

        return response()->json($spaces);
    }

    public function store(Request $request)
    {
        abort_unless(
            in_array($request->user()->role, ['admin', 'manager'], true),
            403,
            "Seuls le gérant et l'administrateur peuvent créer un espace."
        );

        $restaurantId = $request->user()->restaurant_id;

        $data = $request->validate([
            'name' => [
                'required', 'string', 'max:100',
                Rule::unique('menu_spaces', 'name')->where('restaurant_id', $restaurantId),
            ],
            'type' => 'required|in:restaurant,bar,other',
        ], [
            'name.unique' => 'Un espace porte déjà ce nom.',
        ]);

        $names = match ($data['type']) {
            'restaurant' => self::RESTAURANT_CATEGORIES,
            'bar' => self::BAR_CATEGORIES,
            default => [...self::RESTAURANT_CATEGORIES, ...self::BAR_CATEGORIES],
        };

        $space = DB::transaction(function () use ($data, $names, $restaurantId) {
            $space = MenuSpace::create([
                'id' => (string) Str::uuid(),
                'restaurant_id' => $restaurantId,
                'name' => $data['name'],
                'type' => $data['type'],
                'display_order' => MenuSpace::where('restaurant_id', $restaurantId)->count(),
            ]);

            foreach ($names as $index => $name) {
                Category::create([
                    'id' => (string) Str::uuid(),
                    'restaurant_id' => $restaurantId,
                    'menu_space_id' => $space->id,
                    'name' => $name,
                    'slug' => Str::slug($name),
                    'display_order' => $index + 1,
                    'is_active' => true,
                ]);
            }

            return $space;
        });

        LogService::log($request, 'menu.space_created',
            "Espace \"{$space->name}\" créé",
            'menu_space', $space->id);

        return response()->json($space->load('categories'), 201);
    }
}
