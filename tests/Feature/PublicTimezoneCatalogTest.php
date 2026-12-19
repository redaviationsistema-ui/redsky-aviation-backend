<?php

namespace Tests\Feature;

use Tests\TestCase;

class PublicTimezoneCatalogTest extends TestCase
{
    public function test_public_catalog_exposes_dynamic_iana_identifiers(): void
    {
        $response = $this->getJson('/api/v1/public/timezones');

        $response->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('source', 'IANA / PHP DateTimeZone')
            ->assertJsonFragment(['America/Mexico_City'])
            ->assertJsonFragment(['Europe/Madrid']);

        $zones = $response->json('timezones');
        $this->assertNotEmpty($zones);
        $this->assertSame($zones, array_values(array_unique($zones)));
        $this->assertNotContains('UTC', $zones);
    }
}
