# Optional TLS-Impersonating Sidecar (`curl_cffi`)

If your server IP receives Cloudflare `403` challenges when Laravel uses PHP `ext-curl`/`Guzzle` directly against `claude.ai`, run this lightweight local relay so upstream handshakes mimic Chrome TLS + HTTP/2 fingerprints:

```sh
python -m venv .venv
.venv/bin/pip install -r sidecar/requirements.txt   # On Windows: .venv\Scripts\pip install -r sidecar\requirements.txt
python sidecar/claude_tls_relay.py
```

Then set in Laravel `.env` (or in `/claude-mirror/admin`):

```dotenv
CLAUDE_MIRROR_TRANSPORT=sidecar
CLAUDE_MIRROR_SIDECAR_URL=http://127.0.0.1:8789
```
