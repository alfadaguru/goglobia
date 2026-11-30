# rembg background-removal sidecar (visa photo tool — Tier 3)

A tiny local HTTP service that removes the background from a head-shot and returns a
transparent-background PNG. The PHP app (`aiPhotoGenerateService`) then composites the
cutout onto a plain white background and crops to the passport spec with GD.

**Why self-hosted:** the customer's **face photo never leaves this server** — the sidecar
binds to `127.0.0.1`, so only the local PHP app can reach it. No third-party, no
per-image fee, no data egress. This is the privacy-max Tier-3 path chosen in
`docs/VISA-AI-PHOTO-TOOL-TIER3-PROVIDER-RESEARCH-2026-11-30.md`.

> The app works **without** this sidecar — Tier 1 (compliance check) and Tier 2 (guided
> crop) are unaffected. Tier 3 "Make background compliant" simply stays hidden/disabled
> until the sidecar is running and the setting is turned on.

---

## 1. Install (one-time)

Needs Python 3.8+ and ~300 MB for the model (downloaded on first run).

```bash
cd tools/rembg-sidecar
python3 -m venv venv && . venv/bin/activate
pip install rembg onnxruntime pillow
python3 rembg_sidecar.py --check        # prints "rembg_sidecar OK — model=u2net_human_seg"
```

CPU-only is fine for visa volumes (~0.5–2 s/image). For higher throughput, install
`onnxruntime-gpu` on a GPU host instead of `onnxruntime`.

## 2. Run

```bash
REMBG_TOKEN='<a-long-random-secret>' python3 rembg_sidecar.py
# listening on http://127.0.0.1:8077 (model=u2net_human_seg)
```

Environment variables (all optional):

| Var | Default | Meaning |
|---|---|---|
| `REMBG_HOST` | `127.0.0.1` | **keep 127.0.0.1** — never bind 0.0.0.0 / expose publicly |
| `REMBG_PORT` | `8077` | port the PHP app calls |
| `REMBG_TOKEN` | *(empty)* | shared secret; if set, the app must send `X-Rembg-Token` |
| `REMBG_MODEL` | `u2net_human_seg` | human-segmentation model (best for portraits) |
| `REMBG_MAX_BYTES` | `10485760` | reject bodies larger than this |

## 3. systemd (production)

`/etc/systemd/system/rembg-sidecar.service`:

```ini
[Unit]
Description=rembg background-removal sidecar (visa photo tool)
After=network.target

[Service]
Type=simple
User=www-data
WorkingDirectory=/home/goglobia/public_html/tools/rembg-sidecar
Environment=REMBG_HOST=127.0.0.1
Environment=REMBG_PORT=8077
Environment=REMBG_TOKEN=CHANGE_ME_TO_A_LONG_RANDOM_SECRET
ExecStart=/home/goglobia/public_html/tools/rembg-sidecar/venv/bin/python3 rembg_sidecar.py
Restart=on-failure
RestartSec=3
# Harden: no network egress needed after the model is cached.
NoNewPrivileges=true
PrivateTmp=true

[Install]
WantedBy=multi-user.target
```

```bash
sudo systemctl daemon-reload
sudo systemctl enable --now rembg-sidecar
curl -s http://127.0.0.1:8077/health      # {"ok": true, "model": "u2net_human_seg"}
```

## 4. Wire it to the app

In the admin AI settings (`settings.ai_configuration`), set:

- `photo_bg_enabled = true`
- `photo_bg_url = http://127.0.0.1:8077/remove`
- `photo_bg_token = <same REMBG_TOKEN>` (if you set one)

The PHP side (`aiPhotoGenerateService`) reads these, POSTs the image bytes to
`photo_bg_url` with the token header, composites + crops the returned cutout, and stores
it as the traveller's photo. If the sidecar is down or the setting is off, Tier 3 is
simply unavailable and the UI hides the button — nothing else breaks.

## 5. API (for reference)

```
GET  /health   -> 200 {"ok": true, "model": "..."}
POST /remove   -> body: raw image bytes (jpg/png/webp); header X-Rembg-Token if configured
               -> 200 image/png (transparent background), or
                  403 forbidden / 413 too large / 415 unsupported / 500 processing failed
```

Stateless: the image is processed in memory and never written to disk.
