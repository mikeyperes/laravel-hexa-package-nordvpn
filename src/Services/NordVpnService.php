<?php

namespace hexa_package_nordvpn\Services;

use GuzzleHttp\Psr7\Uri;
use GuzzleHttp\Utils;
use hexa_core\Models\Setting;
use hexa_core\Security\Http\SafeOutboundHttpClient;
use hexa_core\Services\CredentialService;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

/**
 * NordVPN SOCKS5 route: service credentials (Hexa Core CredentialService), the selected server,
 * a connection test, and the proxy profile the Browser Worker protected route consumes.
 */
class NordVpnService
{
    private const SERVER_SETTING = 'nordvpn_socks5_server';

    /** JSON map of browser profile => server key, for browsers that must not share the default exit IP. */
    private const BROWSER_SERVERS_SETTING = 'nordvpn_browser_servers';

    /**
     * JSON map of browser profile => {server, node}. Each server name rotates across several NordVPN machines,
     * so a session is pinned to the one machine (IP) that passed its test: a fixed exit IP, one connection slot.
     */
    private const BROWSER_NODES_SETTING = 'nordvpn_browser_nodes';

    private const KNOWN_NODES_SETTING = 'nordvpn_known_nodes';

    public function __construct(private CredentialService $credentials)
    {
    }

    /**
     * The configured SOCKS5 servers, keyed by server key.
     *
     * @return array<string, array{label: string, host: string}>
     */
    public function servers(): array
    {
        return (array) config('nordvpn.servers', []);
    }

    /**
     * The selected server key, falling back to the configured default.
     */
    public function selectedServer(): string
    {
        $key = (string) Setting::getValue(self::SERVER_SETTING, '');

        return array_key_exists($key, $this->servers()) ? $key : (string) config('nordvpn.default_server');
    }

    /**
     * Store the selected server key.
     *
     * @throws \InvalidArgumentException When the key is not a configured server.
     */
    public function selectServer(string $key): void
    {
        if (! array_key_exists($key, $this->servers())) {
            throw new \InvalidArgumentException('Unknown NordVPN server.');
        }
        Setting::setValue(self::SERVER_SETTING, $key, 'packages');
    }

    /**
     * Servers chosen for individual browser profiles (browser profile => server key).
     *
     * @return array<string, string>
     */
    public function browserServers(): array
    {
        $map = json_decode((string) Setting::getValue(self::BROWSER_SERVERS_SETTING, '{}'), true);

        return array_filter(is_array($map) ? $map : [], fn ($key): bool => array_key_exists((string) $key, $this->servers()));
    }

    /**
     * The server a browser profile uses: its own choice when it has one, otherwise the selected server.
     */
    public function serverFor(?string $browserProfile): string
    {
        $own = $browserProfile !== null ? ($this->browserServers()[strtolower(trim($browserProfile))] ?? '') : '';

        return $own !== '' ? $own : $this->selectedServer();
    }

    /**
     * Give one browser profile its own server (a separate exit IP), or clear it with null.
     *
     * @throws \InvalidArgumentException When the profile name or key is invalid.
     */
    public function selectServerFor(string $browserProfile, ?string $key): void
    {
        $browserProfile = strtolower(trim($browserProfile));
        if (preg_match('/^[a-z0-9][a-z0-9_-]{0,79}$/', $browserProfile) !== 1) {
            throw new \InvalidArgumentException('Invalid browser profile.');
        }
        if ($key !== null && ! array_key_exists($key, $this->servers())) {
            throw new \InvalidArgumentException('Unknown NordVPN server.');
        }
        $map = $this->browserServers();
        if ($key === null) {
            unset($map[$browserProfile]);
        } else {
            $map[$browserProfile] = $key;
        }
        Setting::setValue(self::BROWSER_SERVERS_SETTING, json_encode($map, JSON_UNESCAPED_SLASHES), 'packages');
    }

    /**
     * The NordVPN machine (IP) a browser profile is pinned to on its current server, or an empty string.
     */
    public function nodeFor(?string $browserProfile): string
    {
        if ($browserProfile === null) {
            return '';
        }
        $profile = strtolower(trim($browserProfile));
        $pin = $this->browserNodes()[$profile] ?? null;

        return is_array($pin) && ($pin['server'] ?? '') === $this->serverFor($profile) && filter_var($pin['node'] ?? '', FILTER_VALIDATE_IP)
            ? (string) $pin['node']
            : '';
    }

    /**
     * Pin a browser profile to one NordVPN machine on its current server, or clear the pin with null.
     */
    public function pinNode(string $browserProfile, ?string $node): void
    {
        $profile = strtolower(trim($browserProfile));
        $map = $this->browserNodes();
        if ($node === null || ! filter_var($node, FILTER_VALIDATE_IP)) {
            unset($map[$profile]);
        } else {
            $map[$profile] = ['server' => $this->serverFor($profile), 'node' => $node];
        }
        Setting::setValue(self::BROWSER_NODES_SETTING, json_encode($map, JSON_UNESCAPED_SLASHES), 'packages');
    }

    /**
     * @return array<string, mixed>
     */
    private function browserNodes(): array
    {
        $map = json_decode((string) Setting::getValue(self::BROWSER_NODES_SETTING, '{}'), true);

        return is_array($map) ? $map : [];
    }

    /**
     * Whether both service credentials are stored.
     */
    public function configured(): bool
    {
        return $this->credential('username') !== '' && $this->credential('password') !== '';
    }

    /**
     * Proxy profile in the shape the Browser Worker proxy writer accepts. Contains the credentials;
     * internal use only, never render it.
     *
     * @return array<string, string>
     */
    public function proxyProfile(?string $browserProfile = null): array
    {
        $server = $this->servers()[$this->serverFor($browserProfile)] ?? ['label' => '', 'host' => ''];
        $node = $this->nodeFor($browserProfile);

        return [
            'key' => 'nordvpn',
            'name' => 'NordVPN - '.$server['label'],
            'provider' => 'nordvpn',
            'protocol' => 'socks5',
            'endpoint_mode' => 'manual',
            'proxy_auth_mode' => 'username_password',
            'proxy_host' => $node !== '' ? $node : (string) $server['host'],
            'proxy_port' => (string) config('nordvpn.socks5_port', 1080),
            'proxy_username' => $this->credential('username'),
            'proxy_password' => $this->credential('password'),
        ];
    }

    /**
     * A server-side SOCKS5 exit for the proxy package's EgressRouter, with credentials (internal only, never
     * render it). Attempt N uses the Nth server of `nordvpn.egress_servers`, so a retry exits from another IP.
     */
    /** @return list<string> The SOCKS5 server keys server-side exits rotate through. */
    public function egressServerKeys(): array
    {
        $keys = array_values(array_filter(
            (array) config('nordvpn.egress_servers', []),
            fn ($key): bool => is_string($key) && isset($this->servers()[$key]),
        ));

        return $keys === [] ? [$this->selectedServer()] : $keys;
    }

    public function egressExitCount(): int
    {
        return $this->configured() ? count($this->egressServerKeys()) : 0;
    }

    public function httpsExitCount(): int
    {
        return $this->configured() ? count($this->httpsProxyHosts()) : 0;
    }

    public function egressProxyUrl(int $attempt = 0): ?string
    {
        if (! $this->configured()) {
            return null;
        }
        $keys = $this->egressServerKeys();
        $host = (string) ($this->servers()[$keys[max(0, $attempt) % count($keys)]]['host'] ?? '');
        if ($host === '') {
            return null;
        }

        return 'socks5h://'.rawurlencode($this->credential('username')).':'.rawurlencode($this->credential('password'))
            .'@'.$host.':'.(int) config('nordvpn.socks5_port', 1080);
    }

    /**
     * A server-side HTTPS proxy exit from NordVPN's proxy server pool, with credentials (internal only, never
     * render it). Attempt N uses the Nth host of the cached pool, so a retry exits from another IP.
     */
    public function httpsProxyUrl(int $attempt = 0): ?string
    {
        if (! $this->configured()) {
            return null;
        }
        $hosts = $this->httpsProxyHosts();
        if ($hosts === []) {
            return null;
        }
        $host = $hosts[max(0, $attempt) % count($hosts)];

        return 'https://'.rawurlencode($this->credential('username')).':'.rawurlencode($this->credential('password'))
            .'@'.$host.':'.(int) config('nordvpn.https_proxy.port', 89);
    }

    /**
     * Hosts of NordVPN's recommended HTTPS proxy servers, cached. Nord's certificate covers
     * `*.proxy.nordvpn.com`, so each `usNNNN.nordvpn.com` is addressed as `usNNNN.proxy.nordvpn.com`.
     *
     * @return list<string>
     */
    public function httpsProxyHosts(): array
    {
        $config = (array) config('nordvpn.https_proxy', []);
        $size = max(1, (int) ($config['pool_size'] ?? 3));
        $key = 'nordvpn.https_proxy_hosts.'.$size;
        $kept = Cache::get($key);
        if (is_array($kept)) {
            return $kept;
        }

        // Summary: keeps NordVPN's server list, so a retry can take the next server without asking again.
        // Issue: a failed fetch was kept like an answer, as an empty list for 6 hours; the HTTPS exits were gone for that time.
        // Solution: only a list with servers counts as an answer. After a failure the last good list goes on being used and the
        // fetch is tried again after a few minutes; not kept at all, a silent NordVPN would cost every request its full wait.
        // Test: NordVpnServiceTest::test_a_failed_fetch_keeps_the_last_good_list_and_is_tried_again_soon.
        $hosts = $this->fetchHttpsProxyHosts($config, $size);
        if ($hosts !== []) {
            Cache::put($key, $hosts, now()->addHours(max(1, (int) ($config['cache_hours'] ?? 6))));
            Cache::forever($key.'.last', $hosts);

            return $hosts;
        }
        $hosts = array_values((array) Cache::get($key.'.last', []));
        Cache::put($key, $hosts, now()->addMinutes(max(1, (int) ($config['retry_minutes'] ?? 5))));

        return $hosts;
    }

    /**
     * Ask NordVPN which HTTPS proxy servers it recommends now; an empty list when it cannot be read.
     *
     * @param  array<string, mixed>  $config
     * @return list<string>
     */
    private function fetchHttpsProxyHosts(array $config, int $size): array
    {
        try {
            $query = http_build_query([
                'filters[servers_technologies][identifier]' => 'proxy_ssl',
                'filters[country_id]' => (int) ($config['country_id'] ?? 228),
                'limit' => $size,
            ], '', '&', PHP_QUERY_RFC3986);
            $url = (new Uri((string) ($config['servers_api'] ?? '')))->withQuery($query);
            $servers = app(SafeOutboundHttpClient::class)->request('GET', (string) $url, [
                'timeout' => 20,
                'max_redirects' => 5,
                'headers' => ['User-Agent' => Utils::defaultUserAgent()],
            ])->json();
        } catch (\Throwable) {
            return [];
        }
        $hosts = [];
        foreach ((array) $servers as $server) {
            $name = strtolower((string) ($server['hostname'] ?? ''));
            if (preg_match('/^([a-z]{2}\d+)\.nordvpn\.com$/', $name, $m) === 1) {
                $hosts[] = $m[1].'.proxy.nordvpn.com';
            }
        }

        return array_slice($hosts, 0, $size);
    }

    /**
     * Log into the session's SOCKS5 server and report the exit address. Tests the session's pinned machine, or
     * one machine the server name resolves to now (returned as data.node for pinning). Never returns credentials.
     *
     * @return array{success: bool, message: string, data?: array<string, string>}
     */
    public function test(?string $browserProfile = null): array
    {
        if (! $this->configured()) {
            return ['success' => false, 'message' => 'Save the NordVPN service username and password first.'];
        }
        $profile = $this->proxyProfile($browserProfile);
        $node = filter_var($profile['proxy_host'], FILTER_VALIDATE_IP) ? $profile['proxy_host'] : gethostbyname($profile['proxy_host']);
        $node = filter_var($node, FILTER_VALIDATE_IP) ? $node : '';
        $proxy = 'socks5h://'.rawurlencode($profile['proxy_username']).':'.rawurlencode($profile['proxy_password'])
            .'@'.($node !== '' ? $node : $profile['proxy_host']).':'.$profile['proxy_port'];

        try {
            $response = Http::withOptions(['proxy' => $proxy])
                ->timeout((int) config('nordvpn.test_timeout_seconds', 20))
                ->acceptJson()
                ->get((string) config('nordvpn.egress_lookup_url'));
        } catch (\Throwable $exception) {
            // cURL 97: the machine rejected the login. With valid credentials this means the account's
            // simultaneous-connection limit is full; machines already carrying a session keep accepting it.
            return ['success' => false, 'message' => str_contains($exception->getMessage(), 'rejected')
                ? 'NordVPN rejected the login on '.($node !== '' ? $node : $profile['proxy_host']).'. When every new server is rejected, the account\'s connection limit is full; idle NordVPN sessions free up after a while.'
                : 'The NordVPN server did not answer.'];
        }
        if (! $response->successful() || ! filter_var($response->json('ip'), FILTER_VALIDATE_IP)) {
            return ['success' => false, 'message' => 'Connected, but the exit address could not be read.'];
        }
        $data = [
            'ip' => (string) $response->json('ip'),
            'place' => implode(', ', array_filter([(string) $response->json('city'), (string) $response->json('region'), (string) $response->json('country')])),
            'network' => trim((string) preg_replace('/^AS\d+\s+/', '', (string) $response->json('org'))),
            'node' => $node,
        ];

        return [
            'success' => true,
            'message' => 'Connected through NordVPN. Exit '.$data['ip'].' · '.$data['place'].($data['network'] !== '' ? ' · '.$data['network'] : ''),
            'data' => $data,
        ];
    }

    /**
     * Other browser sessions bound to NordVPN that exit through a server, read from the Browser Worker route file.
     *
     * @return array<int, string>
     */
    public function sessionsOn(string $key, ?string $except = null): array
    {
        $writerClass = 'hexa_package_browser_worker\\Services\\BrowserProxyConfigWriter';
        if (! class_exists($writerClass)) {
            return [];
        }
        $except = $except !== null ? strtolower(trim($except)) : null;
        $sessions = [];
        foreach ((array) (app($writerClass)->status()['profiles'] ?? []) as $item) {
            $browser = (string) ($item['browser_profile'] ?? '');
            if ($browser !== '' && $browser !== $except && ($item['profile_key'] ?? '') === 'nordvpn' && $this->serverFor($browser) === $key) {
                $sessions[] = $browser;
            }
        }

        return $sessions;
    }

    /**
     * The server a browser session should use: its own when it has one, otherwise the first configured server no
     * other NordVPN session uses (never another session's IP pool), or null when every server is taken.
     */
    public function ownServerFor(string $browserProfile): ?string
    {
        $profile = strtolower(trim($browserProfile));
        $own = $this->browserServers()[$profile] ?? '';
        if ($own !== '') {
            return $own;
        }
        foreach (array_keys($this->servers()) as $key) {
            if ($this->sessionsOn((string) $key, $profile) === []) {
                return (string) $key;
            }
        }

        return null;
    }

    /**
     * Get a browser session ready for NordVPN: choose its server ($key, else its own, else a free one), test that
     * one server once and pin the machine that answered. On failure the session keeps its previous server and
     * machine. The caller then binds proxyProfile() to the browser and switches its route; restoreBrowser() undoes
     * this step when that fails.
     *
     * @return array{success: bool, message: string, data?: array<string, mixed>}
     */
    public function prepareBrowser(string $browserProfile, ?string $key = null, bool $allowShared = false, bool $newIp = false): array
    {
        $profile = strtolower(trim($browserProfile));
        if (preg_match('/^[a-z0-9][a-z0-9_-]{0,79}$/', $profile) !== 1) {
            return ['success' => false, 'message' => 'Invalid browser profile.'];
        }
        if (! $this->configured()) {
            return ['success' => false, 'message' => 'Save the NordVPN service username and password first.'];
        }
        $chosen = $key !== null && $key !== '';
        $key = $chosen ? $key : $this->ownServerFor($profile);
        $current = $key;
        if ($key === null) {
            return ['success' => false, 'message' => 'Every NordVPN server is already used by another session. Free one, or share one with nordvpn:assign --allow-shared.'];
        }
        if (! array_key_exists($key, $this->servers())) {
            return ['success' => false, 'message' => 'Unknown NordVPN server "'.$key.'". Servers: '.implode(', ', array_keys($this->servers())).'.'];
        }
        $sharing = $newIp ? [] : $this->sessionsOn($key, $profile);
        if ($sharing !== [] && ! $allowShared) {
            return ['success' => false, 'message' => 'Server "'.$key.'" is already used by '.implode(', ', $sharing).'; pick another so this session gets its own IP (or pass --allow-shared).'];
        }

        $previous = $this->browserServers()[$profile] ?? null;
        $previousNode = $this->nodeFor($profile);
        $this->selectServerFor($profile, $key);
        if ($newIp) {
            // New IP: a machine no session uses yet, on a random city from nordvpn.new_ip_servers when no server was
            // named (cities may be shared; machines never are). A Nord host name answers with one machine for about
            // a minute, so the current machine is excluded explicitly. Only DNS is asked here; one machine is tested.
            $taken = array_merge($this->nodesPinnedByOthers($profile), [$previousNode]);
            $cities = $chosen ? [$key] : $this->shuffledCities((string) $current);
            $fresh = '';
            foreach ($cities as $city) {
                $fresh = $this->otherNode($city, (string) ($this->servers()[$city]['host'] ?? ''), $taken);
                if ($fresh !== '') {
                    $key = $city;
                    break;
                }
            }
            if ($fresh === '') {
                $this->restoreBrowser($profile, $previous, $previousNode);

                return ['success' => false, 'message' => 'NordVPN offered no machine that another session is not already using, so the IP would not change. Try New IP again in a minute.'];
            }
            $this->selectServerFor($profile, $key);
            $this->pinNode($profile, $fresh);
        }
        $test = $this->test($profile);
        if (! $test['success']) {
            $this->restoreBrowser($profile, $previous, $previousNode);

            return ['success' => false, 'message' => 'NordVPN test failed on "'.$key.'": '.$test['message'].' The session stays on '.($previous ?? 'the default server').'.'];
        }
        // Pin the machine that passed, so the browser keeps this one exit IP instead of rotating machines.
        $this->pinNode($profile, (string) ($test['data']['node'] ?? '') ?: null);
        $this->rememberNode($key, (string) ($test['data']['node'] ?? ''));

        return [
            'success' => true,
            'message' => $test['message'],
            'data' => [
                'server' => $key,
                'node' => $this->nodeFor($profile),
                'previous_server' => $previous,
                'previous_node' => $previousNode,
            ],
        ];
    }

    /**
     * The nordvpn.new_ip_servers cities in random order, any city other than $current first so New IP changes place.
     *
     * @return array<int, string>
     */
    private function shuffledCities(string $current): array
    {
        $cities = array_values(array_filter((array) config('nordvpn.new_ip_servers', []),
            fn ($key) => is_string($key) && array_key_exists($key, $this->servers())));
        shuffle($cities);
        usort($cities, fn ($a, $b) => (int) ($a === $current) <=> (int) ($b === $current));

        return $cities;
    }

    /**
     * Machines pinned by every NordVPN browser session other than $profile.
     *
     * @return array<int, string>
     */
    private function nodesPinnedByOthers(string $profile): array
    {
        $nodes = [];
        foreach ($this->browserNodes() as $other => $pin) {
            if ($other !== $profile && is_array($pin) && filter_var($pin['node'] ?? '', FILTER_VALIDATE_IP)) {
                $nodes[] = (string) $pin['node'];
            }
        }

        return $nodes;
    }

    /**
     * One NordVPN machine on server $key not in $exclude, or an empty string when none is free. Fresh answers
     * from the system resolver and the configured DNS-over-HTTPS resolvers come first; because a Nord host name
     * answers with one machine for about a minute, machines that already passed a test on this server are the
     * fallback, picked at random so sessions spread over them.
     */
    private function otherNode(string $key, string $host, array $exclude): string
    {
        if ($host === '') {
            return '';
        }
        $resolved = gethostbynamel($host) ?: [];
        foreach ((array) config('nordvpn.doh_resolvers', []) as $resolver) {
            try {
                $query = http_build_query(['name' => $host, 'type' => 'A'], '', '&', PHP_QUERY_RFC3986);
                $url = (new Uri((string) $resolver))->withQuery($query);
                $response = app(SafeOutboundHttpClient::class)->request('GET', (string) $url, [
                    'timeout' => 5,
                    'max_redirects' => 5,
                    'headers' => [
                        'Accept' => 'application/dns-json',
                        'User-Agent' => Utils::defaultUserAgent(),
                    ],
                ])->json();
                $answers = $response['Answer'] ?? [];
            } catch (\Throwable) {
                continue;
            }
            foreach ((array) $answers as $answer) {
                $resolved[] = (string) ($answer['data'] ?? '');
            }
        }
        $usable = fn (array $nodes): array => array_values(array_filter(array_unique($nodes),
            fn ($node) => filter_var($node, FILTER_VALIDATE_IP) && ! in_array($node, $exclude, true)));
        foreach ($usable($resolved) as $node) {
            $this->rememberNode($key, $node);

            return $node;
        }
        $known = $usable((array) ($this->knownNodes()[$key] ?? []));

        return $known !== [] ? $known[array_rand($known)] : '';
    }

    /**
     * Record a machine seen on server $key, keeping the most recent configured number per server.
     */
    private function rememberNode(string $key, string $node): void
    {
        if (! filter_var($node, FILTER_VALIDATE_IP)) {
            return;
        }
        $map = $this->knownNodes();
        $nodes = array_values(array_diff((array) ($map[$key] ?? []), [$node]));
        $nodes[] = $node;
        $map[$key] = array_slice($nodes, -max(1, (int) config('nordvpn.known_nodes_per_server', 20)));
        Setting::setValue(self::KNOWN_NODES_SETTING, json_encode($map, JSON_UNESCAPED_SLASHES), 'packages');
    }

    /**
     * @return array<string, array<int, string>>
     */
    private function knownNodes(): array
    {
        $map = json_decode((string) Setting::getValue(self::KNOWN_NODES_SETTING, '{}'), true);

        return is_array($map) ? $map : [];
    }

    /**
     * Put a browser session back on the server and machine it had before prepareBrowser().
     */
    public function restoreBrowser(string $browserProfile, ?string $server, string $node): void
    {
        $this->selectServerFor($browserProfile, $server);
        $this->pinNode($browserProfile, $node !== '' ? $node : null);
    }

    /**
     * One stored service credential ('username' or 'password'), or an empty string.
     */
    private function credential(string $name): string
    {
        $key = (string) config('nordvpn.credential_keys.'.$name, '');

        return trim((string) $this->credentials->get((string) config('nordvpn.credential_slug', 'nordvpn'), $key));
    }
}
