<?php

namespace hexa_package_nordvpn\Tests\Feature;

require_once dirname(__DIR__).'/Support/PreparesNordVpn.php';

use hexa_package_browser_worker\Services\BrowserProxyConfigWriter;
use hexa_package_nordvpn\Tests\Support\PreparesNordVpn;
use Illuminate\Support\Facades\Http;
use InvalidArgumentException;
use Tests\TestCase;

/** A browser's own server and machine, and what is put back when a change fails. */
final class NordVpnBrowserTest extends TestCase
{
    use PreparesNordVpn;

    /** Prepares the package and stands in for the worker's route file: `other` is on server one. */
    protected function setUp(): void
    {
        parent::setUp();
        $this->prepareNordVpn();
        $this->app->instance(BrowserProxyConfigWriter::class, new class
        {
            /** The routes the worker would report. */
            public function status(): array
            {
                return ['profiles' => [
                    ['browser_profile' => 'other', 'profile_key' => 'nordvpn'],
                    ['browser_profile' => 'elsewhere', 'profile_key' => 'another-provider'],
                ]];
            }
        });
    }

    /** A browser has its own server until it is taken back, whatever the case and spaces of its name. */
    public function test_a_browser_can_have_its_own_server(): void
    {
        $service = $this->nordVpn();
        $service->selectServerFor(' Reader ', 'two');

        $this->assertSame('two', $service->serverFor('reader'));
        $this->assertSame('one', $service->serverFor('someone'));
        $service->selectServerFor('reader', null);
        $this->assertSame('one', $service->serverFor('reader'));
        $this->expectException(InvalidArgumentException::class);
        $service->selectServerFor('../reader', 'two');
    }

    /** A pinned machine counts only on the server it was found on. */
    public function test_a_pinned_machine_belongs_to_its_server(): void
    {
        $service = $this->nordVpn();
        $service->selectServerFor('reader', 'two');
        $service->pinNode('reader', '203.0.113.22');

        $profile = $service->proxyProfile('reader');
        $this->assertSame('203.0.113.22', $profile['proxy_host']);
        $this->assertSame(['nordvpn', 'NordVPN - City Two', 'socks5', '1080', 'fixture user'], [$profile['key'], $profile['name'], $profile['protocol'], $profile['proxy_port'], $profile['proxy_username']]);

        $service->selectServerFor('reader', 'three');
        $this->assertSame('', $service->nodeFor('reader'));
        $this->assertSame('203.0.113.13', $service->proxyProfile('reader')['proxy_host']);
    }

    /** A browser without a server gets the first one no other NordVPN browser is on. */
    public function test_a_free_server_is_chosen_and_the_machine_that_passed_is_pinned(): void
    {
        $this->answerExitLookup();
        $service = $this->nordVpn();

        $this->assertSame(['other'], $service->sessionsOn('one'));
        $result = $service->prepareBrowser('reader');

        $this->assertTrue($result['success']);
        $this->assertSame(['server' => 'two', 'node' => '203.0.113.12', 'previous_server' => null, 'previous_node' => ''], $result['data']);
        $this->assertSame('203.0.113.12', $service->nodeFor('reader'));
    }

    /** A server another browser is on is refused unless sharing is allowed. */
    public function test_a_server_in_use_is_refused_unless_sharing_is_allowed(): void
    {
        $this->answerExitLookup();
        $service = $this->nordVpn();

        $refused = $service->prepareBrowser('reader', 'one');
        $this->assertFalse($refused['success']);
        $this->assertStringContainsString('already used by other', $refused['message']);
        $this->assertSame([], $service->browserServers());
        $this->assertTrue($service->prepareBrowser('reader', 'one', true)['success']);
    }

    /** When the test fails, the browser keeps the server and machine it had. */
    public function test_a_failed_change_leaves_the_browser_as_it_was(): void
    {
        $service = $this->nordVpn();
        $service->selectServerFor('reader', 'two');
        $service->pinNode('reader', '203.0.113.22');
        Http::fake(['*' => Http::response([], 500)]);

        $this->assertFalse($service->prepareBrowser('reader', 'three')['success']);
        $this->assertSame('two', $service->serverFor('reader'));
        $this->assertSame('203.0.113.22', $service->nodeFor('reader'));
    }

    /** A new address is a machine that neither this browser nor another one is on. */
    public function test_a_new_address_is_a_machine_nobody_is_on(): void
    {
        $this->answerExitLookup();
        $this->answerGuardedRequests(static fn (): array => ['Answer' => [['data' => '203.0.113.31'], ['data' => '203.0.113.32'], ['data' => 'not-an-address']]]);
        $service = $this->nordVpn();
        $service->selectServerFor('other', 'two');
        $service->pinNode('other', '203.0.113.31');
        $service->selectServerFor('reader', 'two');
        $service->pinNode('reader', '203.0.113.12');

        $result = $service->prepareBrowser('reader', null, false, true);

        $this->assertTrue($result['success']);
        $this->assertSame('203.0.113.32', $service->nodeFor('reader'));
        $this->assertSame('203.0.113.12', $result['data']['previous_node']);
    }

    /** When every machine is taken, nothing changes and the message says so. */
    public function test_without_a_free_machine_nothing_changes(): void
    {
        $service = $this->nordVpn();
        $service->selectServerFor('reader', 'two');
        $service->pinNode('reader', '203.0.113.12');

        $result = $service->prepareBrowser('reader', null, false, true);

        $this->assertFalse($result['success']);
        $this->assertStringContainsString('no machine', $result['message']);
        $this->assertSame('203.0.113.12', $service->nodeFor('reader'));
    }

    /** Unknown servers and unusable names are refused before anything is saved. */
    public function test_unknown_servers_and_names_are_refused(): void
    {
        $service = $this->nordVpn();

        $this->assertStringContainsString('Unknown NordVPN server', $service->prepareBrowser('reader', 'nowhere')['message']);
        $this->assertSame('Invalid browser profile.', $service->prepareBrowser('a/b')['message']);
        $this->assertSame([], $service->browserServers());
    }
}
