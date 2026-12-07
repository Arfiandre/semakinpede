<?php

namespace Tests\Feature;

use App\Models\SiteSetting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SiteSettingFaviconTest extends TestCase
{
    use RefreshDatabase;

    public function test_tab_bar_favicon_defaults_to_favicon_ico_when_no_custom_logo_uploaded(): void
    {
        SiteSetting::query()->delete();

        $response = $this->get('/');
        $response->assertOk();
        $response->assertSee('<link rel="icon" id="app-favicon" href="'.asset('favicon.ico').'"', false);
    }

    public function test_tab_bar_favicon_matches_logo_uploaded_by_admin(): void
    {
        $customLogo = 'data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==';

        SiteSetting::updateOrCreate(
            ['id' => 1],
            [
                'project_title' => 'Semakin Pede',
                'project_tagline' => 'Komunitas Futures',
                'logo_url' => $customLogo,
            ]
        );

        $response = $this->get('/');
        $response->assertOk();
        $response->assertSee('<link rel="icon" id="app-favicon" href="'.$customLogo.'"', false);
        $response->assertSee('<link rel="apple-touch-icon" href="'.$customLogo.'"', false);
    }

    public function test_admin_can_update_logo_and_it_reflects_in_site_settings(): void
    {
        $admin = User::factory()->create();
        $newLogo = 'https://example.com/media/uploaded-logo.png';

        $this->actingAs($admin)
            ->postJson('/api/settings', [
                'projectTitle' => 'Semakin Pede Official',
                'logoUrl' => $newLogo,
            ])
            ->assertOk()
            ->assertJsonPath('success', true);

        $this->assertDatabaseHas('site_settings', [
            'project_title' => 'Semakin Pede Official',
            'logo_url' => $newLogo,
        ]);

        $response = $this->get('/');
        $response->assertOk();
        $response->assertSee('<link rel="icon" id="app-favicon" href="'.$newLogo.'"', false);
    }

    public function test_admin_can_remove_logo_and_favicon_reverts_to_default(): void
    {
        $admin = User::factory()->create();
        SiteSetting::updateOrCreate(['id' => 1], ['logo_url' => 'https://example.com/old-logo.png']);

        $this->actingAs($admin)
            ->postJson('/api/settings', [
                'logoUrl' => '',
            ])
            ->assertOk();

        $this->assertDatabaseHas('site_settings', [
            'id' => 1,
            'logo_url' => null,
        ]);

        $response = $this->get('/');
        $response->assertOk();
        $response->assertSee('<link rel="icon" id="app-favicon" href="'.asset('favicon.ico').'"', false);
    }

    public function test_unauthenticated_user_cannot_update_site_settings(): void
    {
        $this->postJson('/api/settings', [
            'logoUrl' => 'https://example.com/hacker-logo.png',
        ])->assertUnauthorized();
    }
}
