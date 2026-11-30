#!/usr/bin/env python3
"""
rembg background-removal sidecar for the visa AI photo tool (Tier 3).

A tiny, dependency-light HTTP service that removes the background from an uploaded
head-shot and returns a transparent-background PNG cutout. The PHP app
(aiPhotoGenerateService) then composites the cutout onto a plain white background and
crops it to the passport spec via GD — so the customer's FACE PHOTO NEVER LEAVES OUR
INFRASTRUCTURE (this runs on localhost, bound to 127.0.0.1 by default).

Why a sidecar: the app is framework-less PHP with no ML runtime. rembg (ONNX) is the
privacy-max option — no third-party, no per-image fee, no data egress.

Endpoints:
  GET  /health        -> {"ok": true, "model": "<name>"}  (readiness probe)
  POST /remove        -> body = raw image bytes; returns image/png (transparent bg)

Security:
  - Binds 127.0.0.1 by default (ONLY the local PHP app can reach it). Do NOT expose it.
  - Optional shared-secret header: set REMBG_TOKEN and the app sends X-Rembg-Token.
  - Rejects non-image / oversized bodies.
  - Stateless: never writes the image to disk; processes in memory and discards.

Run (see README.md for systemd):
  pip install rembg onnxruntime pillow      # one-time
  REMBG_MODEL=u2net_human_seg python3 rembg_sidecar.py   # listens on 127.0.0.1:8077

Stdlib HTTP server (no web framework) keeps the install minimal.
"""

import io
import os
import sys
from http.server import BaseHTTPRequestHandler, ThreadingHTTPServer

HOST = os.environ.get("REMBG_HOST", "127.0.0.1")
PORT = int(os.environ.get("REMBG_PORT", "8077"))
TOKEN = os.environ.get("REMBG_TOKEN", "")               # optional shared secret
MODEL = os.environ.get("REMBG_MODEL", "u2net_human_seg")  # human-tuned seg model
MAX_BYTES = int(os.environ.get("REMBG_MAX_BYTES", str(10 * 1024 * 1024)))  # 10MB

# Lazily import the heavy deps so --check / import errors are readable.
try:
    from rembg import remove, new_session
    from PIL import Image
except Exception as e:  # pragma: no cover
    sys.stderr.write(
        "rembg_sidecar: missing dependencies. Run:\n"
        "    pip install rembg onnxruntime pillow\n"
        f"Import error: {e}\n"
    )
    sys.exit(1)

# One session per process (loads the ONNX model once; thread-safe inference).
_SESSION = new_session(MODEL)


def _remove_bg(raw: bytes) -> bytes:
    """Return a transparent-background PNG (RGBA) for the given image bytes."""
    src = Image.open(io.BytesIO(raw)).convert("RGBA")
    out = remove(src, session=_SESSION)           # PIL Image, RGBA, bg alpha=0
    buf = io.BytesIO()
    out.save(buf, format="PNG")
    return buf.getvalue()


class Handler(BaseHTTPRequestHandler):
    protocol_version = "HTTP/1.1"

    def _json(self, code, obj):
        import json
        body = json.dumps(obj).encode()
        self.send_response(code)
        self.send_header("Content-Type", "application/json")
        self.send_header("Content-Length", str(len(body)))
        self.end_headers()
        self.wfile.write(body)

    def _deny(self, code, msg):
        self._json(code, {"ok": False, "error": msg})

    def log_message(self, *args):
        # Quiet by default; never log image bytes or PII.
        pass

    def do_GET(self):
        if self.path == "/health":
            self._json(200, {"ok": True, "model": MODEL})
        else:
            self._deny(404, "not found")

    def do_POST(self):
        if self.path != "/remove":
            self._deny(404, "not found")
            return
        if TOKEN and self.headers.get("X-Rembg-Token", "") != TOKEN:
            self._deny(403, "forbidden")
            return
        try:
            length = int(self.headers.get("Content-Length", "0"))
        except ValueError:
            length = 0
        if length <= 0 or length > MAX_BYTES:
            self._deny(413, "empty or too large")
            return
        raw = self.rfile.read(length)
        # Minimal magic-byte sniff: JPEG/PNG/WEBP only.
        if not (raw[:3] == b"\xff\xd8\xff" or raw[:8] == b"\x89PNG\r\n\x1a\n"
                or (raw[:4] == b"RIFF" and raw[8:12] == b"WEBP")):
            self._deny(415, "unsupported image type")
            return
        try:
            png = _remove_bg(raw)
        except Exception as e:
            sys.stderr.write(f"rembg_sidecar: inference error: {type(e).__name__}\n")
            self._deny(500, "processing failed")
            return
        self.send_response(200)
        self.send_header("Content-Type", "image/png")
        self.send_header("Content-Length", str(len(png)))
        self.end_headers()
        self.wfile.write(png)


def main():
    if "--check" in sys.argv:
        print(f"rembg_sidecar OK — model={MODEL}")
        return
    server = ThreadingHTTPServer((HOST, PORT), Handler)
    sys.stderr.write(f"rembg_sidecar listening on http://{HOST}:{PORT} (model={MODEL})\n")
    try:
        server.serve_forever()
    except KeyboardInterrupt:
        server.shutdown()


if __name__ == "__main__":
    main()
