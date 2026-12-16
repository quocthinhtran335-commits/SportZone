# SportZone realtime image updates

The relay listens on loopback only. PHP sends an authenticated HTTP event after an admin product transaction commits. Browsers connect to `/ws`, receive only a product id, then request the current public image through PHP.

## Windows and XAMPP setup

1. Install Node.js LTS and reopen PowerShell.
2. Create `realtime/config.json` from `realtime/config.example.json`.
3. Generate one random token and put the same value in `realtime/config.json` and `api/core/config.local.php` under `realtime.token`.
4. From the project directory run `npm --prefix realtime install`.
5. Start Apache and MySQL in XAMPP, then run `npm --prefix realtime start`.

Example local PHP configuration

```php
'realtime' => [
    'publish_url' => 'http://127.0.0.1:8081/internal/publish',
    'token' => 'the-same-random-token-as-realtime-config-json',
    'timeout_ms' => 350,
],
```

For a phone on the LAN, add the browser origin used by the site to `allowedOrigins` and open the site through the computer's LAN address. The default browser URL is `ws://<site-host>:8081/ws`. HTTPS deployments should set `window.SZ_WS_URL` to a reverse-proxied `wss://` endpoint and use an HTTPS origin in the allowlist.

The relay intentionally has no public publish route. Requests to `/internal/publish` are accepted only from PHP on loopback with the shared token. The event payload contains only `type` and `productId`.
