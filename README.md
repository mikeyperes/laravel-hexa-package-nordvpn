# laravel-hexa-package-nordvpn

Gives browser sessions and server requests an exit through NordVPN's servers: it keeps the account's service login, gives a browser its own server and address, and offers NordVPN as a way out to the Proxy package. It does not install a VPN on the server and does not start browsers.

## Identity

- Kind: Laravel package, a connector to one outside service
- Package slug: `nordvpn`
- Composer name: `hexawebsystems/laravel-hexa-package-nordvpn`
- PHP namespace: `hexa_package_nordvpn`
- Version: `1.9.4`
- Installed on: Code, Publish

## Required packages and tools

- PHP `^8.2`.
- `hexawebsystems/laravel-hexa-core`, any version: encrypted credentials, settings, guarded web requests (`SafeOutboundHttpClient`), sign-in checks, the credential field, documentation page and the package list.
- Optional: `hexawebsystems/laravel-hexa-package-browser-worker` gives a browser session a NordVPN route; `hexawebsystems/laravel-hexa-package-proxy`, 1.3.1 or later, uses NordVPN as an exit for server requests.

## Features

### A server for each browser session

`NordVpnService::prepareBrowser($browserProfile, $key, $allowShared, $newIp)` picks, tests and pins a session's server: the one asked for, else its own, else the first one no other session uses. It refuses a server another session uses unless sharing is allowed. The session keeps the one machine that passed the test, so its address stays the same. `restoreBrowser()` puts the earlier server back. Main file: `src/Services/NordVpnService.php`.

### A new address

With `$newIp` and no server named, the session moves to a random city of `new_ip_servers`, another city first, on a machine no other session is pinned to. With a server named, it moves to another machine of that server. The machine is found through the system's own name lookup and `doh_resolvers`, or among those that passed a test there before. Only one machine is tested. When NordVPN offers no other one, it says so and the address stays.

### Exits for server requests

Two ways out for the Proxy package's `EgressRouter`, another exit for each attempt. They never change a browser's address.

- `nordvpn`: the SOCKS5 servers under `egress_servers`. Main file: `src/Egress/NordVpnEgressRoute.php`.
- `nordvpn-https`: a small list of NordVPN's HTTPS proxies from its own server list, kept for 6 hours. Main file: `src/Egress/NordVpnHttpsEgressRoute.php`.

### Proxy profile

`proxyProfile($browserProfile)` gives the profile the Browser Worker's proxy writer takes: provider `nordvpn`, SOCKS5, the pinned machine or the server, and the login. The Browser Worker signs in to SOCKS5, because Chrome cannot send that login.

### Connection test

`test($browserProfile)` signs in to the server and gives the exit address, place and network. When every new server refuses the login, the account's limit of connections is full.

## How it is used

Every route needs a signed-in user whose role allows that route name (`web`, `auth`, `locked`, `system_lock`, `two_factor`, `role`).

| Route | Name | What it does |
| --- | --- | --- |
| `GET /nordvpn/settings` | `nordvpn.settings` | The settings page |
| `POST /nordvpn/settings` | `nordvpn.settings.save` | Saves the server |
| `POST /nordvpn/test` | `nordvpn.test` | The **Test connection** button |

Command:

- `nordvpn:assign <session> [server]`: gives a browser session its own server, moves it onto that route and prints the server, exit address and a link to check it. Without a server it shows what the session has now. `--new-ip` gives a new address, `--allow-shared` allows a server another session uses, `--json` prints JSON.

To set it up:

1. Open NordVPN's manual setup in your Nord account and choose to set NordVPN up manually: https://my.nordaccount.com/dashboard/nordvpn/manual-configuration/
2. Open the Service credentials tab. Nord may email a code first.
3. Save the service user name and password on `/nordvpn/settings`. They are not your Nord login.
4. Choose a server and press **Test connection** to see the exit address.
5. In the Browser Console, a browser tied to NordVPN shows a NordVPN route button.

## Settings

Changed on the settings page:

- The service user name and password: stored encrypted by Core's credential store under `nordvpn`.
- `nordvpn_socks5_server`: the server a session uses when it has none of its own. Default `atlanta`.

Kept by the package itself:

- `nordvpn_browser_servers`: each browser session's own server.
- `nordvpn_browser_nodes`: the machine each session is pinned to.
- `nordvpn_known_nodes`: machines that passed a test, up to 20 per server.

`config/nordvpn.php` holds:

- `enabled` (`NORDVPN_PACKAGE_ENABLED`, default `true`): the settings page and routes. `version`.
- `credential_slug`, `credential_keys`: where the login is stored.
- `servers`, `default_server`, `socks5_port` (1080): the SOCKS5 servers. NordVPN has none in Canada.
- `new_ip_servers`, `egress_servers`: the servers for a new address and for server requests.
- `https_proxy`: port 89, the country, the size of the list (3), how long it is kept (6 hours) and when a failed fetch is tried again (5 minutes); until then the last good list is used. Every server in use takes one of the account's connections.
- `egress_lookup_url` (`NORDVPN_EGRESS_LOOKUP_URL`, default `https://ipinfo.io/json`) and `test_timeout_seconds`: the test.
- `doh_resolvers`, `known_nodes_per_server`: how another machine is found.
- `links`: the page with the service login.

## Stored data

No tables. Core keeps the settings and credentials; the list of HTTPS proxies is in the app's cache.

## What it calls

- NordVPN's SOCKS5 servers, its HTTPS proxies (`*.proxy.nordvpn.com`) and its server list (`api.nordvpn.com`).
- `ipinfo.io` for the exit address; `cloudflare-dns.com` and `dns.google` to look up machines.
- Hexa Core: `CredentialService`, `Setting`, `SafeOutboundHttpClient`, `PackageRegistryService` and `DocumentationService`.
- `BrowserProxyConfigWriter` and `BrowserNativeRouteService` of Browser Worker, and `EgressRouter` of Proxy, when installed.

## Code layout

- `src/Services`: the login, servers, addresses and test.
- `src/Egress`: the two ways out.
- `src/Console`: the command.
- `src/Http/Controllers`: the settings page.
- `src/Providers`: registration.

## Tests

Covered: the choice of a server, a browser's own server and machine, what is put back when a change fails, both exits for server requests, the connection test, the routes and the command. Nothing contacts NordVPN.

Run from the application root: `php scripts/test-packages.php --package=laravel-hexa-package-nordvpn`
