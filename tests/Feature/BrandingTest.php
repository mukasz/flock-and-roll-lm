<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Blade;
use Tests\TestCase;

class BrandingTest extends TestCase
{
    use RefreshDatabase;

    public function test_brand_assets_exist_and_are_non_empty(): void
    {
        $assets = [
            'public/favicon.svg',
            'public/favicon.ico',
            'public/apple-touch-icon.png',
            'public/images/flock-and-roll-logo.png',
        ];

        foreach ($assets as $asset) {
            $path = base_path($asset);
            $this->assertFileExists($path, "Missing brand asset: {$asset}");
            $this->assertGreaterThan(0, filesize($path), "Empty brand asset: {$asset}");
        }
    }

    public function test_favicon_svg_replaces_default_laravel_icon(): void
    {
        $svg = file_get_contents(public_path('favicon.svg'));

        $this->assertIsString($svg);
        $this->assertStringContainsString('<svg', $svg);
        $this->assertStringNotContainsString('M17.2 5.633', $svg);
    }

    public function test_app_logo_icon_renders_round_flock_and_roll_image(): void
    {
        $html = Blade::render('<x-app-logo-icon class="size-9" />');

        $this->assertStringContainsString('images/flock-and-roll-logo.png', $html);
        $this->assertStringContainsString('rounded-full', $html);
        $this->assertStringContainsString('object-cover', $html);
        $this->assertStringContainsString('size-9', $html);
        $this->assertStringContainsString('alt="Flock &amp; Roll"', $html);
        $this->assertStringNotContainsString('<path', $html);
        $this->assertStringNotContainsString('M17.2 5.633', $html);
    }

    public function test_app_logo_renders_icon_and_flock_and_roll_name(): void
    {
        $defaultHtml = Blade::render('<x-app-logo />');
        $sidebarHtml = Blade::render('<x-app-logo :sidebar="true" />');

        foreach ([$defaultHtml, $sidebarHtml] as $html) {
            $this->assertStringContainsString('images/flock-and-roll-logo.png', $html);
            $this->assertStringContainsString('rounded-full', $html);
            $this->assertStringContainsString('Flock &amp; Roll', $html);
        }
    }

    public function test_public_and_auth_pages_include_favicon_links_and_logo(): void
    {
        $this->get('/')
            ->assertOk()
            ->assertSee('/favicon.ico', false)
            ->assertSee('/favicon.svg', false)
            ->assertSee('/apple-touch-icon.png', false);

        $this->get('/login')
            ->assertOk()
            ->assertSee('/favicon.ico', false)
            ->assertSee('/favicon.svg', false)
            ->assertSee('/apple-touch-icon.png', false)
            ->assertSee('images/flock-and-roll-logo.png', false);
    }

    public function test_authenticated_layout_renders_flock_and_roll_logo(): void
    {
        $user = User::factory()->create();

        foreach (['/dashboard', '/lobby'] as $uri) {
            $this->actingAs($user)
                ->get($uri)
                ->assertOk()
                ->assertSee('/favicon.ico', false)
                ->assertSee('/favicon.svg', false)
                ->assertSee('/apple-touch-icon.png', false)
                ->assertSee('images/flock-and-roll-logo.png', false)
                ->assertSee('Flock &amp; Roll', false);
        }
    }
}
