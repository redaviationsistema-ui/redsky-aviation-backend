<?php

namespace App\Servicios\Cotizaciones;

use Illuminate\Support\Collection;

final class QuotePreviewResultSorter
{
    public function exact(Collection $quotes): Collection
    {
        return $quotes->sort($this->comparePriceAndAircraftId(...))->values();
    }

    public function repositioned(Collection $quotes): Collection
    {
        return $quotes->sort(function (array $left, array $right): int {
            $distanceComparison = (float) data_get($left, 'repositioning.distance_nm', INF)
                <=> (float) data_get($right, 'repositioning.distance_nm', INF);

            return $distanceComparison ?: $this->comparePriceAndAircraftId($left, $right);
        })->values();
    }

    /** @return array{matches: Collection, pagination: array{total: int, limit: int, offset: int, has_more: bool, next_offset: int|null}} */
    public function page(Collection $sortedQuotes, int $offset, int $limit): array
    {
        $total = $sortedQuotes->count();
        $matches = $sortedQuotes->slice($offset, $limit)->values();
        $hasMore = $offset + $matches->count() < $total;

        return [
            'matches' => $matches,
            'pagination' => [
                'total' => $total,
                'limit' => $limit,
                'offset' => $offset,
                'has_more' => $hasMore,
                'next_offset' => $hasMore ? $offset + $matches->count() : null,
            ],
        ];
    }

    private function comparePriceAndAircraftId(array $left, array $right): int
    {
        return ((float) ($left['total'] ?? 0) <=> (float) ($right['total'] ?? 0))
            ?: ((int) ($left['aircraft_id'] ?? 0) <=> (int) ($right['aircraft_id'] ?? 0));
    }
}
