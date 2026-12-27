<?php

namespace hexa_package_nordvpn\Tests\Feature;

require_once dirname(__DIR__).'/Support/PreparesNordVpn.php';

use hexa_package_nordvpn\Tests\Support\PreparesNordVpn;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use InvalidArgumentException;
use Tests\TestCase;

/** Servers, exits for server requests and the connection test, without contacting NordVPN. */
final class NordVpnServiceTest extends TestCase
{
    use PreparesNordVpn;

    /** Prepares the package for one test. */
    protected function setUp(): void
    {
        parent::setUp();
        $this->prepareNordVpn();
    }

    /** The default server is used until another known one is saved. */
    public function test_the_selected_server_starts_at_the_default_and_keeps_a_known_choice(): void
    {
        $this->assertSame('one', $this->nordVpn()->selectedServer());

        $this->nordVpn()->selectServer('two');

        $this->assertSame('two', $this->nordVpn()->selectedServer());
        $this->expectException(InvalidArgumentException::class);
        $this->nordVpn()->selectServer('nowhere');
    }

    /** A saved server that is no longer in the list falls back to the default. */
    public function test_a_saved_server_that_is_gone_falls_back_to_the_default(): void
    {
        $this->nordVpn()->selectServer('three');
        config(['nordvpn.servers' => array_slice((array) config('nordvpn.servers'), 0, 2, true)]);

        $this->assertSame('one', $this->nordVpn()->selectedServer());
    }

    /** Server requests take turns over the known exit servers, and the login is written safely in the address. */
    public function test_server_requests_take_turns_over_the_known_exit_servers(): void
    {
        $service = $this->nordVpn();

        $this->assertSame(['two', 'three'], $service->egressServerKeys());
        $this->assertSame(2, $service->egressExitCount());
        $this->assertSame('socks5h://fixture%20user:p%3Aa%2Fss@203.0.113.12:1080', $service->egressProxyUrl(0));
        $this->assertStringEndsWith('@203.0.113.13:1080', (string) $service->egressProxyUrl(1));
        $this->assertSame($service->egressProxyUrl(0), $service->egressProxyUrl(2));
    }

    /** With no known exit server in the settings, the selected one is the only exit. */
    public function test_the_selected_server_is_the_exit_when_none_is_listed(): void
    {
        config(['nordvpn.egress_servers' => ['unknown']]);

        $this->assertSame(['one'], $this->nordVpn()->egressServerKeys());
    }

    /** Only real server names of the answer are used, under the name NordVPN's certificate covers, and the list is kept. */
    public function test_the_https_exits_come_from_the_server_list_and_are_kept(): void
    {
        $this->answerGuardedRequests(static fn (): array => [
            ['hostname' => 'us1001.nordvpn.com'],
            ['hostname' => 'us1002.example.com'],
            ['hostname' => 'US1003.nordvpn.com'],
            ['hostname' => 'us1004.nordvpn.com'],
        ]);
        $service = $this->nordVpn();

        $this->assertSame(['us1001.proxy.nordvpn.com', 'us1003.proxy.nordvpn.com'], $service->httpsProxyHosts());
        $this->assertSame(2, $service->httpsExitCount());
        $this->assertSame('https://fixture%20user:p%3Aa%2Fss@us1003.proxy.nordvpn.com:89', $service->httpsProxyUrl(1));
        $this->assertCount(1, $this->asked);
        parse_str((string) parse_url($this->asked[0], PHP_URL_QUERY), $query);
        $this->assertSame('proxy_ssl', $query['filters']['servers_technologies']['identifier']);
        $this->assertSame('2', $query['limit']);
    }

    /** A failed fetch, or an answer without servers, never replaces a good list, and is tried again soon. */
    public function test_a_failed_fetch_keeps_the_last_good_list_and_is_tried_again_soon(): void
    {
        $answer = [];
        $this->answerGuardedRequests(static function () use (&$answer): array {
            return $answer ?? throw new \RuntimeException('NordVPN does not answer');
        });
        $service = $this->nordVpn();

        $this->assertSame([], $service->httpsProxyHosts());
        $answer = [['hostname' => 'us1001.nordvpn.com']];
        $this->assertSame([], $service->httpsProxyHosts());
        $this->assertCount(1, $this->asked);

        $this->travel(6)->minutes();
        $this->assertSame(['us1001.proxy.nordvpn.com'], $service->httpsProxyHosts());

        $answer = null;
        $this->travel(7)->hours();
        $this->assertSame(['us1001.proxy.nordvpn.com'], $service->httpsProxyHosts());
        $this->assertSame(1, $service->httpsExitCount());
        $this->assertCount(3, $this->asked);

        $answer = [['hostname' => 'us1002.nordvpn.com']];
        $this->travel(6)->minutes();
        $this->assertSame(['us1002.proxy.nordvpn.com'], $service->httpsProxyHosts());
    }

    /** Without a saved login there is no exit of either kind, and nothing is asked. */
    public function test_without_a_login_there_is_no_exit(): void
    {
        $this->saveLogin('fixture user', '');
        $service = $this->nordVpn();

        $this->assertFalse($service->configured());
        $this->assertSame(0, $service->egressExitCount());
        $this->assertSame(0, $service->httpsExitCount());
        $this->assertNull($service->egressProxyUrl());
        $this->assertNull($service->httpsProxyUrl());
        $this->assertFalse($service->test()['success']);
        $this->assertSame([], $this->asked);
    }

    /** A passing test reports the exit address and the machine, never the login. */
    public function test_the_connection_test_reports_the_exit_and_never_the_login(): void
    {
        $this->answerExitLookup();

        $result = $this->nordVpn()->test();

        $this->assertTrue($result['success']);
        $this->assertSame(['ip' => '198.51.100.7', 'place' => 'Sampletown, Sample State, US', 'network' => 'Sample Network', 'node' => '203.0.113.11'], $result['data']);
        $this->assertStringNotContainsString('fixture', json_encode($result, JSON_THROW_ON_ERROR));
        $this->assertStringNotContainsString('p:a', json_encode($result, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));
    }

    /** An answer without an address is not a pass. */
    public function test_an_answer_without_an_address_fails_the_test(): void
    {
        Http::fake(['*' => Http::response(['city' => 'Sampletown'])]);

        $this->assertFalse($this->nordVpn()->test()['success']);
    }

    /** A refused login is told from a server that does not answer. */
    public function test_a_refused_login_is_told_from_a_silent_server(): void
    {
        $error = 'User was rejected by the SOCKS5 server';
        Http::fake(function () use (&$error): void {
            throw new ConnectionException($error);
        });

        $this->assertStringContainsString('rejected the login on 203.0.113.11', $this->nordVpn()->test()['message']);
        $error = 'Connection timed out';
        $this->assertSame('The NordVPN server did not answer.', $this->nordVpn()->test()['message']);
    }
}
