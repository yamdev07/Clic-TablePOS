<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\ActivityLog;
use App\Services\ActivityCatalog;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Validation\Rule;

/**
 * Journal d'activité du restaurant (audit) : administrateur et gérant uniquement.
 * Les compteurs sont calculés ici pour toute la période, pas seulement pour la page affichée.
 */
class LogController extends Controller
{
    private const TIMEZONE = 'Africa/Porto-Novo';

    public function index(Request $request)
    {
        abort_unless(
            in_array($request->user()->role, ['admin', 'manager'], true),
            403,
            'Accès réservé aux administrateurs et aux gérants'
        );

        $filters = $request->validate([
            'category' => ['nullable', Rule::in(ActivityCatalog::CATEGORIES)],
            'scope' => ['nullable', Rule::in(['all', 'operational', 'audit'])],
            'search' => ['nullable', 'string', 'max:100'],
            'date_from' => ['nullable', 'date_format:Y-m-d'],
            'date_to' => ['nullable', 'date_format:Y-m-d'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        // Base commune aux lignes et aux compteurs : le restaurant, la période et la recherche
        $base = ActivityLog::where('restaurant_id', $request->user()->restaurant_id);

        if (! empty($filters['date_from'])) {
            $base->where('created_at', '>=', $this->dayBound($filters['date_from'], false));
        }
        if (! empty($filters['date_to'])) {
            $base->where('created_at', '<=', $this->dayBound($filters['date_to'], true));
        }
        if (! empty($filters['search'])) {
            $term = '%'.addcslashes($filters['search'], '%_\\').'%';
            $base->where(function ($q) use ($term) {
                $q->where('description', 'like', $term)
                    ->orWhere('user_name', 'like', $term)
                    ->orWhere('action', 'like', $term)
                    ->orWhere('entity_id', 'like', $term);
            });
        }

        $perAction = (clone $base)
            ->selectRaw('action, COUNT(*) AS total')
            ->groupBy('action')
            ->pluck('total', 'action');

        $category = $filters['category'] ?? null;
        $scope = $filters['scope'] ?? 'all';
        $query = clone $base;

        if ($category || $scope !== 'all') {
            $actions = $perAction->keys()->filter(function ($action) use ($category, $scope) {
                if ($category && ActivityCatalog::categoryOf($action) !== $category) {
                    return false;
                }
                if ($scope === 'operational') {
                    return ActivityCatalog::isOperational($action);
                }
                if ($scope === 'audit') {
                    return ! ActivityCatalog::isOperational($action);
                }

                return true;
            })->values()->all();

            $query->whereIn('action', $actions);
        }

        $page = $query->orderByDesc('created_at')->orderByDesc('id')
            ->paginate((int) ($filters['per_page'] ?? 50))
            ->through(fn (ActivityLog $log) => $this->present($log));

        return response()->json(array_merge($page->toArray(), ['counts' => $this->counts($perAction)]));
    }

    /** Uniquement ce que l'écran affiche : jamais les anciennes valeurs ni le navigateur de l'utilisateur. */
    private function present(ActivityLog $log): array
    {
        return [
            'id' => $log->id,
            'action' => $log->action,
            'description' => $log->description ?: $log->action,
            'user_name' => $log->user_name,
            'entity_type' => $log->entity_type,
            'entity_id' => $log->entity_id,
            'ip_address' => $log->ip_address,
            'created_at' => $log->created_at?->toIso8601String(),
            'category' => ActivityCatalog::categoryOf($log->action),
            'badge' => ActivityCatalog::badgeOf($log->action),
            'is_operational' => ActivityCatalog::isOperational($log->action),
        ];
    }

    private function counts(Collection $perAction): array
    {
        $categories = array_fill_keys(ActivityCatalog::CATEGORIES, 0);
        $total = 0;
        $operational = 0;

        foreach ($perAction as $action => $count) {
            $count = (int) $count;
            $total += $count;
            $categories[ActivityCatalog::categoryOf($action)] += $count;
            if (ActivityCatalog::isOperational($action)) {
                $operational += $count;
            }
        }

        return [
            'total' => $total,
            'operational' => $operational,
            'audit' => $total - $operational,
            'categories' => $categories,
        ];
    }

    /** Début ou fin du jour du restaurant, converti dans le fuseau de stockage de Laravel. */
    private function dayBound(string $day, bool $end): Carbon
    {
        $date = Carbon::createFromFormat('Y-m-d', $day, self::TIMEZONE);

        return ($end ? $date->endOfDay() : $date->startOfDay())->setTimezone(config('app.timezone'));
    }
}
