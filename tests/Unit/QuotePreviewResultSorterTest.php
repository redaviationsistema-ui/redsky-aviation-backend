<?php

namespace Tests\Unit;

use App\Servicios\Cotizaciones\QuotePreviewResultSorter;
use Illuminate\Support\Collection;
use Tests\TestCase;

class QuotePreviewResultSorterTest extends TestCase
{
    public function test_exact_quotes_sort_by_price_then_aircraft_id_and_page_without_duplicates(): void
    {
        $sorter = new QuotePreviewResultSorter;
        $sorted = $sorter->exact(new Collection([
            ['aircraft_id' => 9, 'total' => 3000],
            ['aircraft_id' => 275, 'total' => 1600],
            ['aircraft_id' => 8, 'total' => 1600],
            ['aircraft_id' => 2, 'total' => 2400],
        ]));

        $firstPage = $sorter->page($sorted, 0, 2);
        $secondPage = $sorter->page($sorted, $firstPage['pagination']['next_offset'], 2);

        $this->assertSame([8, 275], $firstPage['matches']->pluck('aircraft_id')->all());
        $this->assertSame([2, 9], $secondPage['matches']->pluck('aircraft_id')->all());
        $this->assertSame(4, $firstPage['pagination']['total']);
        $this->assertTrue($firstPage['pagination']['has_more']);
        $this->assertFalse($secondPage['pagination']['has_more']);
        $this->assertSame(
            [8, 275, 2, 9],
            $firstPage['matches']->concat($secondPage['matches'])->pluck('aircraft_id')->all(),
        );
    }

    public function test_repositioned_quotes_keep_reposition_distance_priority_then_price_and_aircraft_id(): void
    {
        $sorted = (new QuotePreviewResultSorter)->repositioned(new Collection([
            ['aircraft_id' => 5, 'total' => 1000, 'repositioning' => ['distance_nm' => 20]],
            ['aircraft_id' => 9, 'total' => 1400, 'repositioning' => ['distance_nm' => 10]],
            ['aircraft_id' => 3, 'total' => 1200, 'repositioning' => ['distance_nm' => 10]],
            ['aircraft_id' => 4, 'total' => 1200, 'repositioning' => ['distance_nm' => 10]],
        ]));

        $this->assertSame([3, 4, 9, 5], $sorted->pluck('aircraft_id')->all());
    }
}
