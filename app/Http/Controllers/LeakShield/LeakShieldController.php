<?php

namespace App\Http\Controllers\LeakShield;

use App\Http\Controllers\Controller;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;

abstract class LeakShieldController extends Controller
{
    /** @return array{0: LengthAwarePaginator, 1: array{current_page: int, per_page: int, total: int}} */
    protected function paginate(Builder $query, Request $request, int $default = 25): array
    {
        $perPage = (int) $request->query('per_page', $default);
        $perPage = in_array($perPage, [10, 25, 50, 100], true) ? $perPage : $default;
        $page = $query->paginate($perPage)->withQueryString();

        return [$page, ['current_page' => $page->currentPage(), 'per_page' => $page->perPage(), 'total' => $page->total()]];
    }

    /** "Contains" pattern for a search term (works the same on SQLite and MySQL) */
    protected function like(string $term): string
    {
        return '%' . $term . '%';
    }
}
