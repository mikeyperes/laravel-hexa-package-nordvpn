<?php

namespace hexa_package_nordvpn\Tests\Feature;

require_once dirname(__DIR__).'/Support/PreparesNordVpn.php';

use hexa_package_browser_worker\Services\BrowserNativeRouteService;
use hexa_package_browser_worker\Services\BrowserProxyConfigWriter;
use hexa_package_nordvpn\Egress\NordVpnEgressRoute;
use hexa_package_nordvpn\Egress\NordVpnHttpsEgressRoute;
use hexa_package_nordvpn\Tests\Support\PreparesNordVpn;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/** The settings page's routes, the command and the two exits offered to the Proxy package. */
final class NordVpnEntryPointsTest extends TestCase
{
    use PreparesNordVpn;

    /** Prepares the package for one test. */
    protected function setUp(): void
    {
        parent::setUp();
        $this->prepareNordVpn();
    }

    /** Every page and action sits behind the full sign-in checks. */
    public function test_every_route_keeps_the_full_sign_in_checks(): void
    {
        foreach (['nordvpn.settings', 'nordvpn.settings.save', 'nordvpn.test'] as $name) {
            $this->assertSame(['web', 'auth', 'locked', 'system_lock', 'two_factor', 'role'], Route::getRoutes()->getByName($name)?->middleware(), $name);
        }
    }

    /** The settings page saves a known server and refuses another; the test button says what is missing. */
    public function test_the_settings_page_saves_a_known_server_and_tests_the_login(): void
    {
        $this->withoutMiddleware();
        $this->postJson(route('nordvpn.settings.save'), ['server' => 'three'])->assertOk()->assertJsonPath('success', true);
        $this->assertSame('three', $this->nordVpn()->selectedServer());
        $this->postJson(route('nordvpn.settings.save'), ['server' => 'nowhere'])->assertUnprocessable();

        $this->saveLogin('', '');
        $this->postJson(route('nordvpn.test'))->assertUnprocessable()->assertJsonPath('success', false);
    }

    /** Both exits give the Proxy package the service's own answers. */
    public function test_both_exits_give_the_services_own_answers(): void
    {
        $this->answerGuardedRequests(static fn (): array => [['hostname' => 'us1001.nordvpn.com']]);
        $socks = $this->app->make(NordVpnEgressRoute::class);
        $https = $this->app->make(NordVpnHttpsEgressRoute::class);

        $this->assertSame(['nordvpn', true, 2, $this->nordVpn()->egressProxyUrl(1)], [$socks->key(), $socks->available(), $socks->exitCount(), $socks->proxyUrl(1)]);
        $this->assertSame(['nordvpn-https', true, 1, $this->nordVpn()->httpsProxyUrl()], [$https->key(), $https->available(), $https->exitCount(), $https->proxyUrl()]);
    }

    /** The command assigns a server, writes the route, switches the browser and reports the exit. */
    public function test_the_command_assigns_a_server_and_reports_the_exit(): void
    {
        $this->answerExitLookup();
        $worker = $this->standInForTheWorker(switches: true);

        $this->assertSame(0, Artisan::call('nordvpn:assign', ['profile' => 'Reader', 'server' => 'two', '--json' => true]));

        $report = json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR);
        $this->assertTrue($report['success']);
        $this->assertSame(['reader', 'two', '203.0.113.12', '198.51.100.7'], [$report['profile'], $report['server_key'], $report['node'], $report['ip']]);
        $this->assertStringNotContainsString('fixture user', json_encode($report, JSON_THROW_ON_ERROR));
        $this->assertSame(['203.0.113.12'], $worker->hosts);
    }

    /** When the browser cannot switch, its earlier server and route are put back. */
    public function test_the_command_puts_the_earlier_server_back_when_the_switch_fails(): void
    {
        $this->answerExitLookup();
        $this->nordVpn()->selectServerFor('reader', 'three');
        $worker = $this->standInForTheWorker(switches: false);

        $this->assertSame(1, Artisan::call('nordvpn:assign', ['profile' => 'reader', 'server' => 'two', '--json' => true]));

        $this->assertStringContainsString('could not switch', Artisan::output());
        $this->assertSame('three', $this->nordVpn()->serverFor('reader'));
        $this->assertSame(['203.0.113.12', '203.0.113.13'], $worker->hosts);
    }

    /** Stands in for Browser Worker: it notes each host written and switches or refuses. */
    private function standInForTheWorker(bool $switches): object
    {
        $writer = new class
        {
            /** @var list<string> */
            public array $hosts = [];

            /** No other browser is on NordVPN. */
            public function status(): array
            {
                return ['profiles' => []];
            }

            /** Notes the host of the route that would be written. */
            public function write(array $profile, ?string $browserProfile = null): array
            {
                $this->hosts[] = $profile['proxy_host'];

                return ['success' => true];
            }
        };
        $this->app->instance(BrowserProxyConfigWriter::class, $writer);
        $this->app->instance(BrowserNativeRouteService::class, new class($switches)
        {
            /** Keeps whether the switch works. */
            public function __construct(private readonly bool $switches) {}

            /** The switch's answer. */
            public function switch(string $profile, string $route, bool $reapply = false): array
            {
                return ['success' => $this->switches, 'message' => 'stand-in answer'];
            }

            /** The exit the browser would have. */
            public function egress(string $profile, bool $fresh = false): array
            {
                return ['success' => true, 'message' => 'Exit address checked.', 'data' => ['provider' => 'nordvpn', 'route_mode' => 'protected_proxy', 'ip' => '198.51.100.7', 'city' => 'Sampletown', 'checked_at' => '2026-01-31T12:00:00+00:00']];
            }
        });

        return $writer;
    }
}
