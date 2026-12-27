<?php

namespace hexa_package_nordvpn\Tests\Support;

use hexa_core\Models\Setting;
use hexa_core\Security\Http\OutboundHttpRequest;
use hexa_core\Security\Http\OutboundHttpResponse;
use hexa_core\Security\Http\OutboundUrlGuard;
use hexa_core\Security\Http\SafeOutboundHttpClient;
use hexa_core\Services\CredentialService;
use hexa_package_nordvpn\Services\NordVpnService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Mockery;

/** Sets NordVPN up for a test with made-up servers and login, so that nothing leaves the test. */
trait PreparesNordVpn
{
    /** @var list<string> Addresses the package asked for through Hexa Core's guarded client. */
    protected array $asked = [];

    /** Prepares settings, three servers whose hosts are plain addresses (no name lookup), and a closed network. */
    protected function prepareNordVpn(): void
    {
        if (! Schema::hasTable('settings')) {
            Schema::create('settings', function (Blueprint $table): void {
                $table->id();
                $table->string('key')->unique();
                $table->text('value')->nullable();
                $table->string('group')->default('general');
                $table->string('type')->nullable();
                $table->string('label')->nullable();
                $table->integer('sort_order')->default(0);
                $table->timestamps();
            });
        }
        Setting::query()->where('key', 'like', 'nordvpn_%')->delete();
        Setting::flushRuntimeCache();
        Cache::flush();
        Http::preventStrayRequests();
        config([
            'nordvpn.servers' => [
                'one' => ['label' => 'City One', 'host' => '203.0.113.11'],
                'two' => ['label' => 'City Two', 'host' => '203.0.113.12'],
                'three' => ['label' => 'City Three', 'host' => '203.0.113.13'],
            ],
            'nordvpn.default_server' => 'one',
            'nordvpn.egress_servers' => ['two', 'three', 'unknown'],
            'nordvpn.new_ip_servers' => ['two'],
            'nordvpn.doh_resolvers' => ['https://dns.google/resolve'],
            'nordvpn.https_proxy.pool_size' => 2,
        ]);
        $this->answerGuardedRequests(static fn (): array => []);
        $this->saveLogin('fixture user', 'p:a/ss');
    }

    /** Gives the package a saved login; empty texts stand for none. */
    protected function saveLogin(string $username, string $password): void
    {
        $credentials = Mockery::mock(CredentialService::class);
        $credentials->shouldReceive('get')->andReturnUsing(static fn (string $slug, string $key): ?string => match ([$slug, $key]) {
            ['nordvpn', 'service_username'] => $username,
            ['nordvpn', 'service_password'] => $password,
            default => null,
        });
        $this->app->instance(CredentialService::class, $credentials);
        $this->app->forgetInstance(NordVpnService::class);
    }

    /**
     * Answers every request the package sends through Hexa Core's guarded client.
     *
     * @param  callable(string): array<mixed>  $answer
     */
    protected function answerGuardedRequests(callable $answer): void
    {
        $this->app->instance(SafeOutboundHttpClient::class, new SafeOutboundHttpClient(
            new OutboundUrlGuard(static fn (): array => ['93.184.216.34']),
            function (OutboundHttpRequest $request) use ($answer): OutboundHttpResponse {
                $this->asked[] = $request->target->url;

                return new OutboundHttpResponse(200, ['Content-Type' => 'application/json'], json_encode($answer($request->target->url), JSON_THROW_ON_ERROR));
            },
        ));
    }

    /** Makes the exit-address lookup answer with one address. */
    protected function answerExitLookup(string $ip = '198.51.100.7'): void
    {
        Http::fake(['*' => Http::response(['ip' => $ip, 'city' => 'Sampletown', 'region' => 'Sample State', 'country' => 'US', 'org' => 'AS64500 Sample Network'])]);
    }

    /** The service under test. */
    protected function nordVpn(): NordVpnService
    {
        return $this->app->make(NordVpnService::class);
    }
}
