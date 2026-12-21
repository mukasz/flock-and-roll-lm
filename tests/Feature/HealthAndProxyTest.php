<?php

namespace Tests\Feature;

use App\Providers\AppServiceProvider;
use Illuminate\Support\Facades\URL;
use Tests\TestCase;

class HealthAndProxyTest extends TestCase
{
    public function test_health_check_endpoint_returns_ok(): void
    {
        $response = $this->get('/up');

        $response->assertOk();
    }

    public function test_trusts_forwarded_proto_headers_from_reverse_proxy(): void
    {
        $response = $this->withHeaders([
            'X-Forwarded-Proto' => 'https',
            'X-Forwarded-Host' => 'flock-and-roll.onrender.com',
        ])->get('/');

        $response->assertRedirect('https://flock-and-roll.onrender.com/login');
        $this->assertTrue(request()->isSecure());
        $this->assertSame('https://flock-and-roll.onrender.com/lobby', url('/lobby'));
    }

    public function test_forces_https_url_scheme_in_production_environment(): void
    {
        $originalEnv = $this->app['env'];

        try {
            $this->app['env'] = 'production';
            (new AppServiceProvider($this->app))->boot();

            $this->assertStringStartsWith('https://', url('/lobby'));
        } finally {
            $this->app['env'] = $originalEnv;
            URL::forceScheme(null);
        }
    }
}
