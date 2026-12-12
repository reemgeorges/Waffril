<?php

namespace Tests\Feature\Platform;

use App\Providers\AppServiceProvider;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\URL;
use Tests\TestCase;

/**
 * Admin links raised by a web order (which reaches Laravel through the BFF on
 * the private network as http://backend-web:8080) must point to the public
 * APP_URL, like those raised by a mobile order.
 */
class PublicRootUrlTest extends TestCase
{
    public function test_production_links_use_app_url_even_for_an_internal_request_host(): void
    {
        config(['app.url' => 'https://api.example.test']);
        $this->app['env'] = 'production';
        $this->app->instance('request', Request::create('http://backend-web:8080/api/v1/customer/carts/1/checkout', 'POST'));
        URL::setRequest($this->app['request']);

        AppServiceProvider::pinRootUrl();

        $this->assertSame('https://api.example.test/admin/orders/38', url('/admin/orders/38'));
    }

    public function test_other_environments_keep_the_request_host(): void
    {
        config(['app.url' => 'https://api.example.test']);
        $this->app['env'] = 'local';
        URL::forceRootUrl(null);
        $this->app->instance('request', Request::create('http://localhost:8000/x'));
        URL::setRequest($this->app['request']);

        AppServiceProvider::pinRootUrl();

        $this->assertSame('http://localhost:8000/admin', url('/admin'));
    }

    protected function tearDown(): void
    {
        URL::forceRootUrl(null);
        URL::forceScheme(null);
        parent::tearDown();
    }
}
