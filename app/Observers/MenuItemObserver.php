<?php

namespace App\Observers;

use App\Models\MenuItem;

class MenuItemObserver
{
    public function created(MenuItem $menuItem): void
    {
        $menuItem->loadMissing('category');

        (new RestaurantObserver)->ensureRequiredSpiceOptionsForItem($menuItem);
    }
}
