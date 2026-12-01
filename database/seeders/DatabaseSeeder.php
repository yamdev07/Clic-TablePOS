<?php

namespace Database\Seeders;

use App\Models\Category;
use App\Models\CashRegister;
use App\Models\PaymentNumber;
use App\Models\MenuItem;
use App\Models\Restaurant;
use App\Models\Table;
use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class DatabaseSeeder extends Seeder
{
    public function run(): void
    {
               if (app()->environment('production')) {
            $this->command->error('Ce seeder crée des comptes de démonstration : il est interdit en production.');

            return;
        }

        if (Restaurant::where('slug', 'clicettable-cafe')->exists()) {
            $this->command->warn('Le restaurant de démonstration existe déjà : rien à faire. Utilisez migrate:fresh --seed pour repartir de zéro.');

            return;
        }

        $this->command->info('🚀 Démarrage du seeding Clic&Table...');

        $restaurantId = (string) Str::uuid();

        Restaurant::create([
            'id' => $restaurantId,
            'name' => 'Clic&Table Café',
            'slug' => 'clicettable-cafe',
            'email' => 'contact@clicettable.com',
            'phone' => '+221 78 123 45 67',
            'address' => 'Dakar, Sénégal',
            'ifu' => '0201810034567',
            'rccm' => 'CI-ABJ-2022-B-12345',
            'currency' => 'XOF',
            'status' => 'active',
        ]);

        $users = [
            ['name' => 'Admin Clic&Table', 'email' => 'admin@clicettable.com', 'role' => 'admin', 'password' => 'password123'],
            ['name' => 'Jean Serveur', 'email' => 'serveur@clicettable.com', 'role' => 'waiter', 'password' => 'password123'],
            ['name' => 'Pierre Cuisinier', 'email' => 'cuisine@clicettable.com', 'role' => 'kitchen', 'password' => 'password123'],
            ['name' => 'Marie Caissière', 'email' => 'cashier@clicettable.com', 'role' => 'cashier', 'password' => 'password123'],
            ['name' => 'Paul Manager', 'email' => 'manager@clicettable.com', 'role' => 'manager', 'password' => 'password123'],
        ];

        foreach ($users as $userData) {
            User::create([
                'id' => (string) Str::uuid(),
                'restaurant_id' => $restaurantId,
                'name' => $userData['name'],
                'email' => $userData['email'],
                'password' => Hash::make($userData['password']),
                'role' => $userData['role'],
                'is_active' => true,
            ]);
        }

        $categories = [
            ['name' => 'Entrées', 'slug' => 'entrees', 'display_order' => 1],
            ['name' => 'Plats Principaux', 'slug' => 'plats-principaux', 'display_order' => 2],
            ['name' => 'Grillades', 'slug' => 'grillades', 'display_order' => 3],
            ['name' => 'Desserts', 'slug' => 'desserts', 'display_order' => 4],
            ['name' => 'Boissons', 'slug' => 'boissons', 'display_order' => 5],
        ];

                // Les cinq catégories par défaut sont déjà créées avec le restaurant (RestaurantObserver) :
        // on les retrouve par leur slug au lieu d'en créer en double.
        $categoryIds = [];
        foreach ($categories as $catData) {
            $category = Category::firstOrCreate(
                ['restaurant_id' => $restaurantId, 'slug' => $catData['slug']],
                [
                    'id' => (string) Str::uuid(),
                    'name' => $catData['name'],
                    'display_order' => $catData['display_order'],
                    'is_active' => true,
                ]
            );
            $categoryIds[$catData['name']] = $category->id;
        }

        $menuItems = [
            // Entrées
            [
                'name' => 'Beignets de Poisson',
                'category' => 'Entrées',
                'price' => 4000,
                'preparation_time' => 12,
                'is_available' => true,
                'description' => 'Beignets croustillants de mérou épicés avec sauce tartare maison',
                'image_url' => 'https://images.unsplash.com/photo-1526234362653-3b75a0c07438?auto=format&fit=crop&w=600&q=80',
            ],
            [
                'name' => 'Pastels au Thon (x5)',
                'category' => 'Entrées',
                'price' => 3000,
                'preparation_time' => 10,
                'is_available' => true,
                'description' => 'Chausson croustillant farci au thon pimenté et sauce rougail',
                'image_url' => 'https://images.unsplash.com/photo-1601050690597-df0568f70950?auto=format&fit=crop&w=600&q=80',
            ],
            [
                'name' => 'Samoussas Viande (x4)',
                'category' => 'Entrées',
                'price' => 2500,
                'preparation_time' => 10,
                'is_available' => true,
                'description' => 'Triangles feuilletés au boeuf haché, persil et épices douces',
                'image_url' => 'https://images.unsplash.com/photo-1601050690117-94f5f6fa8bd7?auto=format&fit=crop&w=600&q=80',
            ],
            [
                'name' => 'Salade César Dakaroise',
                'category' => 'Entrées',
                'price' => 3500,
                'preparation_time' => 8,
                'is_available' => true,
                'description' => 'Poulet fumé émincé, croûtons au manioc, parmesan et sauce césar',
                'image_url' => 'https://images.unsplash.com/photo-1546793665-c74683f339c1?auto=format&fit=crop&w=600&q=80',
            ],
            [
                'name' => 'Caesar Salad',
                'category' => 'Entrées',
                'price' => 1800,
                'preparation_time' => 8,
                'is_available' => true,
                'description' => 'Fresh romaine lettuce, shaved parmesan, crisp croutons and creamy Caesar dressing.',
                'image_url' => 'https://images.unsplash.com/photo-1546793665-c74683f339c1?auto=format&fit=crop&w=800&q=80',
            ],

            // Plats Principaux
            [
                'name' => 'Thiéboudienne Rouge (Penda Mbaye)',
                'category' => 'Plats Principaux',
                'price' => 6500,
                'preparation_time' => 25,
                'is_available' => true,
                'description' => 'Riz rouge au thiof (mérou blanc) mijoté, carottes, chou et manioc',
                'image_url' => 'https://images.unsplash.com/photo-1541832676-9b763b0239ab?auto=format&fit=crop&w=600&q=80',
            ],
            [
                'name' => 'Yassa au Poulet Fermier',
                'category' => 'Plats Principaux',
                'price' => 5500,
                'preparation_time' => 20,
                'is_available' => true,
                'description' => 'Poulet mariné au citron vert et oignons caramélisés, riz blanc cassé',
                'image_url' => 'https://images.unsplash.com/photo-1598515214211-89d3c73ae83b?auto=format&fit=crop&w=600&q=80',
            ],
            [
                'name' => 'Mafé de Boeuf Fondant',
                'category' => 'Plats Principaux',
                'price' => 5800,
                'preparation_time' => 22,
                'is_available' => true,
                'description' => "Ragoût mijoté à la pâte d'arachide onctueuse, patate douce et gombo",
                'image_url' => 'https://images.unsplash.com/photo-1547928576-a4a33237cbc3?auto=format&fit=crop&w=600&q=80',
            ],
            [
                'name' => 'Attiéké Garba Thon Braisé',
                'category' => 'Plats Principaux',
                'price' => 4500,
                'preparation_time' => 15,
                'is_available' => true,
                'description' => 'Semoule de manioc fine, pavé de thon frit aux piments et oignons frais',
                'image_url' => 'https://images.unsplash.com/photo-1534422298391-e4f8c172dddb?auto=format&fit=crop&w=600&q=80',
            ],
            [
                'name' => 'Frites de Patate Douce Maison',
                'category' => 'Plats Principaux',
                'price' => 2000,
                'preparation_time' => 8,
                'is_available' => true,
                'description' => 'Bâtonnets croustillants relevés à la fleur de sel et paprika doux',
                'image_url' => 'https://images.unsplash.com/photo-1585238342024-78d387f4a707?auto=format&fit=crop&w=800&q=80',
            ],
            [
                'name' => 'Classic Cheeseburger & Frites',
                'category' => 'Plats Principaux',
                'price' => 5000,
                'preparation_time' => 14,
                'is_available' => true,
                'description' => 'Steak pur boeuf façonné main, cheddar affiné, sauce maison et frites dorées',
                'image_url' => 'https://images.unsplash.com/photo-1568901346375-23c9450c58cd?auto=format&fit=crop&w=600&q=80',
            ],
            [
                'name' => 'Grilled Chicken Wrap & Frites',
                'category' => 'Plats Principaux',
                'price' => 4500,
                'preparation_time' => 12,
                'is_available' => true,
                'description' => 'Galette de blé garnie de poulet grillé émincé, salade croquante et sauce yogourt',
                'image_url' => 'https://images.unsplash.com/photo-1626700051175-6818013e1d4f?auto=format&fit=crop&w=600&q=80',
            ],
            [
                'name' => 'Margherita pizza',
                'category' => 'Plats Principaux',
                'price' => 1800,
                'preparation_time' => 12,
                'is_available' => true,
                'description' => 'Fresh mozzarella, tomato sauce, and basil on our signature wood-fired crust.',
                'image_url' => 'https://images.unsplash.com/photo-1574071318508-1cdbab80d002?auto=format&fit=crop&w=800&q=80',
            ],
            [
                'name' => 'Gourmet Beef Burger',
                'category' => 'Plats Principaux',
                'price' => 1800,
                'preparation_time' => 14,
                'is_available' => true,
                'description' => 'Fresh beef patty, vintage cheddar, tomato sauce, and lettuce on toasted brioche.',
                'image_url' => 'https://images.unsplash.com/photo-1568901346375-23c9450c58cd?auto=format&fit=crop&w=800&q=80',
            ],
            [
                'name' => 'Pizza Pepperoni au Feu de Bois',
                'category' => 'Plats Principaux',
                'price' => 6000,
                'preparation_time' => 15,
                'is_available' => true,
                'description' => 'Pâte artisanale levée 48h, sauce tomate San Marzano, mozzarella fondante et pepperoni',
                'image_url' => 'https://images.unsplash.com/photo-1513104890138-7c749659a591?auto=format&fit=crop&w=600&q=80',
            ],

            // Grillades
            [
                'name' => "Choukouya d'Agneau Grillé",
                'category' => 'Grillades',
                'price' => 7500,
                'preparation_time' => 20,
                'is_available' => true,
                'description' => 'Morceaux tendres rôtis au feu de bois avec épices kan-kan et oignons',
                'image_url' => 'https://images.unsplash.com/photo-1555939594-58d7cb561ad1?auto=format&fit=crop&w=600&q=80',
            ],
            [
                'name' => 'Capitaine Entier Braisé',
                'category' => 'Grillades',
                'price' => 8500,
                'preparation_time' => 30,
                'is_available' => true,
                'description' => 'Poisson frais grillé au feu de bois, marinade aux herbes et alloco doré',
                'image_url' => 'https://images.unsplash.com/photo-1519708227418-c8fd9a32b7a2?auto=format&fit=crop&w=600&q=80',
            ],
            [
                'name' => 'Alloco Banane Plantain',
                'category' => 'Grillades',
                'price' => 2000,
                'preparation_time' => 10,
                'is_available' => true,
                'description' => "Bananes plantains mûres frites à l'huile de palme rouge, sauce pimentée",
                'image_url' => 'https://images.unsplash.com/photo-1528735602780-2552fd46c7af?auto=format&fit=crop&w=600&q=80',
            ],

            // Desserts
            [
                'name' => 'Thiagry au Lait Caillé & Muscade',
                'category' => 'Desserts',
                'price' => 2500,
                'preparation_time' => 5,
                'is_available' => true,
                'description' => 'Couscous de mil sucré, yaourt brassé vanillé, raisins secs et muscade',
                'image_url' => 'https://images.unsplash.com/photo-1551024709-8f23befc6f87?auto=format&fit=crop&w=600&q=80',
            ],
            [
                'name' => 'Fondant au Chocolat & Baobab',
                'category' => 'Desserts',
                'price' => 3200,
                'preparation_time' => 10,
                'is_available' => true,
                'description' => "Coeur coulant au cacao pur d'Abidjan parfumé à la pulpe de pain de singe",
                'image_url' => 'https://images.unsplash.com/photo-1606313564200-e75d5e30476c?auto=format&fit=crop&w=600&q=80',
            ],

            // Boissons
            [
                'name' => 'Bissap Frais à la Menthe (50cl)',
                'category' => 'Boissons',
                'price' => 1500,
                'preparation_time' => 2,
                'is_available' => true,
                'description' => "Infusion de fleurs d'hibiscus séchées, menthe fraîche et touche de fleur d'oranger",
                'image_url' => 'https://images.unsplash.com/photo-1556881286-fc6915169721?auto=format&fit=crop&w=600&q=80',
            ],
            [
                'name' => 'Jus de Gingembre & Ananas',
                'category' => 'Boissons',
                'price' => 1500,
                'preparation_time' => 3,
                'is_available' => true,
                'description' => 'Pur jus énergisant pressé minute avec une pointe de citron',
                'image_url' => 'https://images.unsplash.com/photo-1546173159-315724a31696?auto=format&fit=crop&w=600&q=80',
            ],
            [
                'name' => 'Coca-Cola (33cl)',
                'category' => 'Boissons',
                'price' => 1000,
                'preparation_time' => 1,
                'is_available' => true,
                'description' => 'Boisson gazeuse rafraîchissante servie fraîche avec glaçons',
                'image_url' => 'https://images.unsplash.com/photo-1622483767028-3f66f32aef97?auto=format&fit=crop&w=600&q=80',
            ],
            [
                'name' => 'Sprite Citron-Lime (33cl)',
                'category' => 'Boissons',
                'price' => 1000,
                'preparation_time' => 1,
                'is_available' => true,
                'description' => 'Soda pétillant au goût vif de citron et lime',
                'image_url' => 'https://images.unsplash.com/photo-1625772299848-391b6a87d7b3?auto=format&fit=crop&w=600&q=80',
            ],
            [
                'name' => 'Fanta Orange (33cl)',
                'category' => 'Boissons',
                'price' => 1000,
                'preparation_time' => 1,
                'is_available' => true,
                'description' => "Boisson fruitée pétillante à l'orange",
                'image_url' => 'https://images.unsplash.com/photo-1581009146145-b5ef050c2e1e?auto=format&fit=crop&w=600&q=80',
            ],
            [
                'name' => 'Eau Minérale Céleste (1.5L)',
                'category' => 'Boissons',
                'price' => 1000,
                'preparation_time' => 1,
                'is_available' => true,
                'description' => 'Eau minérale de source naturelle, pure, fraîche et désaltérante',
                'image_url' => 'storage/menu-items/image.jpg',
            ],
            [
                'name' => 'Bière Gazelle Fraîche (65cl)',
                'category' => 'Boissons',
                'price' => 2200,
                'preparation_time' => 2,
                'is_available' => true,
                'description' => 'Bière blonde locale emblématique, bien frappée, servie dans son verre givré',
                'image_url' => 'https://images.unsplash.com/photo-1535958636474-b021ee887b13?auto=format&fit=crop&w=800&q=80',
            ],
        ];

        foreach ($menuItems as $index => $item) {
            $imagePath = $this->storeMenuImage($restaurantId, $item['image_url'] ?? null, $item['name']);

            MenuItem::create([
                'id' => (string) Str::uuid(),
                'restaurant_id' => $restaurantId,
                'category_id' => $categoryIds[$item['category']],
                'name' => $item['name'],
                'description' => $item['description'],
                'image' => $imagePath,
                'price' => $item['price'],
                'preparation_time' => $item['preparation_time'],
                'display_order' => $index + 1,
                'is_available' => true,
                'is_active' => true,
            ]);
        }

        // Suppléments / Extras
        $supplements = [
            ['name' => 'Portion Alloco croustillant', 'price_delta' => 1000, 'is_available' => true],
            ['name' => 'Frites de patates douces maison', 'price_delta' => 1000, 'is_available' => true],
            ['name' => 'Sauce verte pimentée du chef', 'price_delta' => 500, 'is_available' => true],
            ['name' => 'Attiéké supplémentaire au beurre', 'price_delta' => 500, 'is_available' => true],
            ['name' => 'Œuf au plat fermier', 'price_delta' => 300, 'is_available' => true],
            ['name' => 'Ramequin Sauce Graine maison', 'price_delta' => 700, 'is_available' => true],
        ];

        $this->seedSupplements($restaurantId, $supplements);

        for ($i = 1; $i <= 12; $i++) {
            $row = floor(($i - 1) / 4);
            $col = ($i - 1) % 4;

            Table::create([
                'id' => (string) Str::uuid(),
                'restaurant_id' => $restaurantId,
                'number' => (string) $i,
                'name' => "Table $i",
                'capacity' => $i % 3 == 0 ? 6 : 4,
                'status' => 'free',
                'x_position' => $col * 150 + 50,
                'y_position' => $row * 150 + 50,
                'qr_code' => 'https://clicettable.com/t/'.Str::random(8),
            ]);
        }

              $this->seedCashDesk($restaurantId);

        $this->command->info('✅ Base remplie avec '.count($menuItems).' plats, leurs images, les suppléments, les tables et la caisse.');
    }

    private function seedCashDesk(string $restaurantId): void
    {
        CashRegister::create(['restaurant_id' => $restaurantId, 'name' => 'Caisse Principale', 'location' => 'Accueil & Salle Principale', 'is_active' => true]);
        CashRegister::create(['restaurant_id' => $restaurantId, 'name' => 'Caisse Bar', 'location' => 'Comptoir Bar', 'is_active' => true]);

        $numbers = [
            ['operator' => 'mtn_momo', 'phone_number' => '+22997001122', 'beneficiary_name' => 'Chez Awa - Caisse Principale'],
            ['operator' => 'moov_money', 'phone_number' => '+22996001122', 'beneficiary_name' => 'Chez Awa - Caisse Bar'],
            ['operator' => 'celtiis_cash', 'phone_number' => '+22995001122', 'beneficiary_name' => 'Chez Awa - Caisse VIP'],
        ];

        foreach ($numbers as $number) {
            PaymentNumber::create($number + ['restaurant_id' => $restaurantId, 'is_active' => true]);
        }
    }

    private function seedSupplements(string $restaurantId, array $supplements): void
    {
        $table = (new \App\Models\RestaurantSupplement)->getTable();

        if (! Schema::hasTable($table)) {
            return;
        }

        $hasDisplayOrder = Schema::hasColumn($table, 'display_order');
        $hasIsAvailable = Schema::hasColumn($table, 'is_available');

        foreach ($supplements as $index => $supp) {
            $payload = [
                'id' => (string) Str::uuid(),
                'restaurant_id' => $restaurantId,
                'name' => $supp['name'],
                'price_delta' => $supp['price_delta'],
            ];

            if ($hasDisplayOrder) {
                $payload['display_order'] = $index + 1;
            }
            if ($hasIsAvailable) {
                $payload['is_available'] = $supp['is_available'];
            }

            \App\Models\RestaurantSupplement::create($payload);
        }
    }

    private function storeMenuImage(string $restaurantId, ?string $source, string $itemName): ?string
    {
        if (! $source) {
            return null;
        }

        $targetDir = "menu-items/{$restaurantId}";
        $filename = Str::slug($itemName).'-'.Str::random(6);

        try {
            if (Str::startsWith($source, ['http://', 'https://'])) {
                $response = Http::timeout(10)->get($source);
                if (! $response->successful() || empty($response->body())) {
                    $this->command->warn("⚠️ Image non récupérée pour « {$itemName} »");
                    return null;
                }

                $mime = $response->header('Content-Type') ?? '';
                $ext = match (true) {
                    str_contains($mime, 'png') => 'png',
                    str_contains($mime, 'webp') => 'webp',
                    default => 'jpg',
                };

                $path = "{$targetDir}/{$filename}.{$ext}";
                Storage::disk('public')->put($path, $response->body());
                return $path;
            }

            // Fichier local éventuel (ex. dans public/ ou storage/app/public/)
            $relative = ltrim($source, '/');
            $candidates = [
                base_path($relative),
                public_path($relative),
                storage_path("app/public/{$relative}"),
            ];

            foreach ($candidates as $candidate) {
                if (File::exists($candidate)) {
                    $ext = File::extension($candidate) ?: 'jpg';
                    $path = "{$targetDir}/{$filename}.{$ext}";
                    Storage::disk('public')->put($path, File::get($candidate));
                    return $path;
                }
            }

            $this->command->warn("⚠️ Fichier image local introuvable pour « {$itemName} » ({$source})");
            return null;
        } catch (\Throwable $e) {
            $this->command->warn("⚠️ Erreur image pour « {$itemName} » : ".$e->getMessage());
            return null;
        }
    }
}
