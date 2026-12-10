<?php

namespace Tests\Feature;

use Tests\TestCase;

class UndanganRouteTest extends TestCase
{
    /**
     * Test that the /undangan route serves the invitation HTML file.
     */
    public function test_undangan_route_serves_invitation_html(): void
    {
        $response = $this->get('/undangan');

        $response->assertOk()
            ->assertSee('The Next Market Opportunity: ARE YOU READY?')
            ->assertSee('<meta property="og:title" content="Undangan The Next Market Opportunity">', false)
            ->assertSee('<meta property="og:url" content="'.route('undangan').'">', false);
    }

    public function test_invitation_preview_title_displays_the_guest_name_from_the_url(): void
    {
        $response = $this->get('/undangan?to=Ibu-Lisda%0A%26%20Delvin&source=wa');

        $response->assertOk()
            ->assertSee('<title>Undangan untuk Lisda &amp; Delvin</title>', false)
            ->assertSee('<meta property="og:title" content="Undangan untuk Lisda &amp; Delvin">', false)
            ->assertSee('<meta property="og:url" content="'.route('undangan').'?to=Ibu-Lisda%0A%26%20Delvin">', false)
            ->assertSee('<meta property="og:image" content="'.asset('undangan-preview.jpg').'">', false);
    }

    public function test_invitation_preview_preserves_a_name_after_an_empty_salutation(): void
    {
        $response = $this->get('/undangan?tamu=%20Pak%20Arif');

        $response->assertOk()
            ->assertSee('<meta property="og:title" content="Undangan untuk Pak Arif">', false)
            ->assertSee('<meta property="og:url" content="'.route('undangan').'?to=%20Pak%20Arif">', false);
    }

    public function test_invitation_preview_escapes_quotes_in_the_guest_name(): void
    {
        $response = $this->get('/undangan?guest=Rani%22%20Putri');

        $response->assertOk()
            ->assertSee('<meta property="og:title" content="Undangan untuk Rani&quot; Putri">', false);
    }
}
