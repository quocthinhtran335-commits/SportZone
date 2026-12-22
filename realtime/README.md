# SportZone realtime image updates

The relay listens on loopback only (`127.0.0.1:8081`). PHP sends an authenticated HTTP event after an admin product transaction commits. Browsers connect to `/ws`, receive only a product id, then request the current public image through PHP.

## Windows and XAMPP setup (localhost)

1. Install Node.js LTS and reopen PowerShell.
2. Create `realtime/config.json` from `realtime/config.example.json` (never commit `realtime/config.json` or real tokens/LAN IPs).
3. Generate one random token (at least 32 characters) and put the same value in `realtime/config.json` (`token`) and `api/core/config.local.php` (`realtime.token`).
4. From the project directory run `npm --prefix realtime install`.
5. Start Apache and MySQL in XAMPP, then run `npm --prefix realtime start`.

Example local PHP configuration (`api/core/config.local.php`):

```php
'realtime' => [
    'publish_url' => 'http://127.0.0.1:8081/internal/publish',
    'token' => 'the-same-random-token-as-realtime-config-json',
    'timeout_ms' => 350,
],
```

When opened on `http://localhost/...` or `http://127.0.0.1/...`, `assets/js/modules/realtime.js` connects to `ws://localhost:8081/ws` (or `ws://127.0.0.1:8081/ws`) by default.

## Phone demo over Wi-Fi (LAN) via Apache `/ws` proxy

Keep the Node relay bound to `127.0.0.1:8081` — do **not** set `host` to `0.0.0.0` and do **not** open port `8081` in Windows Firewall. Instead, let Apache reverse-proxy only `/ws` to Node:

1. **Enable Apache proxy modules** in XAMPP `apache/conf/httpd.conf` (uncomment these lines and restart Apache):

   ```apache
   LoadModule proxy_module modules/mod_proxy.so
   LoadModule proxy_http_module modules/mod_proxy_http.so
   LoadModule proxy_wstunnel_module modules/mod_proxy_wstunnel.so
   ```

2. **Proxy only `/ws`** in your Apache VirtualHost (or `httpd.conf` / `httpd-vhosts.conf`):

   ```apache
   ProxyRequests Off
   ProxyPreserveHost On

   ProxyPass        "/ws" "ws://127.0.0.1:8081/ws"
   ProxyPassReverse "/ws" "ws://127.0.0.1:8081/ws"
   ```

   > **Security note:** Never proxy `/internal/publish` or `/` to port `8081`. The Node server also rejects non-loopback or forwarded requests (`X-Forwarded-For`, `Forwarded`, `X-Forwarded-Host`) to `/internal/publish` with `403 Forbidden`.

3. **Allow the exact browser `Origin`** in `realtime/config.json` (`allowedOrigins`):
   - Include the scheme (`http://` or `https://`), the LAN IP or domain reachable from the phone, and the port if it is not the default (`:80` for HTTP, `:443` for HTTPS). Do **not** include a path like `/SportZone`.
   - Sample values (replace `192.168.1.10` with your machine's LAN IP or domain):

     ```json
     "allowedOrigins": [
       "http://localhost",
       "http://127.0.0.1",
       "http://192.168.1.10",
       "http://192.168.1.10:8080",
       "https://shop.example.com"
     ]
     ```

4. **Browser WebSocket URL (`window.SZ_WS_URL`)**:
   - When the page is opened via a LAN IP, domain name, or HTTPS, `assets/js/modules/realtime.js` automatically resolves `/ws` using the page's protocol (`ws:` for HTTP, `wss:` for HTTPS) and current `host` (including non-default ports).
   - You can also override it explicitly **before** `initRealtime()` runs by setting `window.SZ_WS_URL` (either a relative path like `'/ws'` or a full URL like `'ws://192.168.1.10/ws'` or `'wss://shop.example.com/ws'`).

5. **Demo verification checklist (PC + Phone on same Wi-Fi)**:
   - Open the same product page on the PC (`http://localhost/SportZone/user/product.html?id=...` or `http://<LAN-IP>/SportZone/...`) and on the phone (`http://<LAN-IP>/SportZone/user/product.html?id=...`).
   - Confirm both devices establish a WebSocket connection to `/ws`.
   - Change the product's primary image in Admin and confirm the updated image appears on both PC and phone without reloading the page.
   - Stop `npm --prefix realtime start`, change an image (or verify disconnected state), then start Node again: both devices automatically reconnect with exponential backoff and run a catch-up sync on `open`.

The relay intentionally has no public publish route. Requests to `/internal/publish` are accepted only directly from PHP on loopback with the shared token. The event payload contains only `type` and `productId`.

The Apache project directory must honor .htaccess (or have an equivalent
server-level deny rule for the entire /SportZone/realtime path). This protects
Node source, dependencies and secrets from normal file serving and does not
affect the distinct /ws reverse-proxy location. After deploying, verify this
with a harmless temporary file in a staging copy. If a real token was exposed
in a previous deployment, replace it in both private config files and restart
the relay; denying the directory does not revoke a copied token.

The relay defaults to 256 total WebSockets and 64 per direct TCP peer. Set
maxClientsPerPeer or SPORTZONE_REALTIME_MAX_CLIENTS_PER_PEER to tune the second
bound (1–10000). A reverse proxy appears as a single peer. If it enforces its
own per-client limits, set the relay's peer cap to the relay's total cap.
Forwarded address headers do not determine the relay's per-peer bucket.
