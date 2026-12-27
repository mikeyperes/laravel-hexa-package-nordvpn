# What this package owns

The NordVPN account: its credentials, server choice and exit routes.

- `.proxy.nordvpn.com`: the outside service's own proxy addresses; only this package connects to them.
- `nordvpn_browser_servers`: the setting that says which server each browser session has.

## How to call it

- Call `hexa_package_nordvpn\Services\NordVpnService`: `prepareBrowser` gives a session a server and address, `proxyProfile` the profile to connect with, `test` the exit address.
- Call `hexa_package_proxy\Egress\EgressRouter`, not this package, to send a server request out through NordVPN.
