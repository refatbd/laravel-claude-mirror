"""Lightweight HTTP-to-Chrome-TLS streaming relay for Laravel Claude Mirror."""

import os
from aiohttp import web
from curl_cffi.requests import AsyncSession

HOP_BY_HOP_HEADERS = {
    "connection",
    "keep-alive",
    "proxy-authenticate",
    "proxy-authorization",
    "te",
    "trailers",
    "transfer-encoding",
    "upgrade",
    "content-encoding",
    "content-length",
    "host",
}


async def handle_health(_request: web.Request) -> web.Response:
    return web.json_response({"ok": True, "service": "claude-mirror-tls-sidecar"})


async def handle_relay(request: web.Request) -> web.StreamResponse:
    target_url = request.headers.get("X-Claude-Relay-Url", "").strip()
    if not target_url.startswith("https://") and not target_url.startswith("http://"):
        return web.json_response({"error": "Missing or invalid X-Claude-Relay-Url"}, status=400)

    method = request.headers.get("X-Claude-Relay-Method", "GET").strip().upper()
    impersonate = request.headers.get("X-Claude-Relay-Impersonate", "chrome").strip() or "chrome"
    proxy = request.headers.get("X-Claude-Relay-Proxy", "").strip() or None

    forward_headers = {}
    for key, value in request.headers.items():
        lower = key.lower()
        if lower.startswith("x-claude-relay-") or lower in HOP_BY_HOP_HEADERS:
            continue
        forward_headers[key] = value

    body = await request.read()
    payload = body if len(body) > 0 else None

    session = AsyncSession(impersonate=impersonate, timeout=180)
    try:
        upstream = await session.request(
            method=method,
            url=target_url,
            headers=forward_headers,
            data=payload,
            proxy=proxy,
            allow_redirects=False,
            stream=True,
        )
    except Exception as exc:
        await session.close()
        return web.json_response({"error": f"Upstream relay error: {exc}"}, status=502)

    resp_headers = {}
    for k, v in upstream.headers.items():
        if k.lower() in HOP_BY_HOP_HEADERS:
            continue
        resp_headers[k] = v

    stream_resp = web.StreamResponse(status=upstream.status_code, headers=resp_headers)
    await stream_resp.prepare(request)

    try:
        async for chunk in upstream.aiter_content():
            if chunk:
                await stream_resp.write(chunk)
        await stream_resp.write_eof()
    finally:
        await upstream.aclose()
        await session.close()

    return stream_resp


def create_app() -> web.Application:
    app = web.Application(client_max_size=50 * 1024 * 1024)
    app.router.add_get("/health", handle_health)
    app.router.add_post("/relay", handle_relay)
    return app


if __name__ == "__main__":
    host = os.environ.get("CLAUDE_SIDECAR_HOST", "127.0.0.1")
    port = int(os.environ.get("CLAUDE_SIDECAR_PORT", "8789"))
    web.run_app(create_app(), host=host, port=port)
