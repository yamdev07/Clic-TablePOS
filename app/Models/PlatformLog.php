<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;

/** Journal des actions de la plateforme. */
class PlatformLog extends Model
{
    public const UPDATED_AT = null;

    protected $guarded = [];

    public static function record(Request $request, string $action, string $type, string $id, string $name, string $details): void
    {
        $actor = $request->user();
        $real = $request->attributes->get('platform_actor', ['name' => $actor->name, 'role' => $actor->role]);

        static::create([
            'actor_id' => $actor->id,
            'actor_name' => $real['name'],
            'actor_role' => $real['role'],
            'action' => $action,
            'target_type' => $type,
            'target_id' => $id,
            'target_name' => $name,
            'details' => $details,
        ]);
    }
}
