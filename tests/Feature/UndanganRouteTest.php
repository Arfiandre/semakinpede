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

        $response->assertOk();
        $this->assertStringContainsString(
            'The Next Market Opportunity: ARE YOU READY?',
            file_get_contents($response->baseResponse->getFile()->getPathname())
        );
    }
}
