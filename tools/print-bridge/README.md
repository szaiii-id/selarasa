# SelaRasa Local Print Bridge

`print-bridge` is a small, standard-library-only Go daemon that sits on the
cashier PC and writes ESC/POS bytes from the SelaRasa POS web app to a thermal
printer on the local network (TCP 9100) or a USB device node. Browsers cannot
open raw TCP sockets, so the POS sends the already-rendered ESC/POS stream to
this local HTTP service instead.

The bridge binds to `127.0.0.1:9199` by default and never talks to the backend,
database, or printer gateway. All document rendering, numbering, routing, and
audit history happen server-side in Laravel; the bridge only validates the
target and forwards bytes.

## Build and run

Requires Go 1.22 or newer. There are no third-party dependencies.

```bash
cd tools/print-bridge
go build -o selarasa-print-bridge .
./selarasa-print-bridge --token "choose-a-long-random-token"
```

Or run directly during development:

```bash
PRINT_BRIDGE_TOKEN="dev-token" go run . --allow-loopback --mock-printer
```

The token is mandatory. Put the same token in the POS "Pengaturan Printer"
local settings; every request must send it in `X-Bridge-Token`.

### Flags

| Flag | Default | Purpose |
|---|---|---|
| `--listen` | `127.0.0.1:9199` | HTTP listen address. Keep it on loopback. Env: `PRINT_BRIDGE_LISTEN`. |
| `--token` | env `PRINT_BRIDGE_TOKEN` | Shared bridge token. Required. |
| `--allowed-origins` | localhost / `selarasa` frontend ports | Comma-separated browser origins allowed by CORS. Env: `PRINT_BRIDGE_ALLOWED_ORIGINS`. |
| `--allow-loopback` | `false` | Permit printer targets on `127.0.0.0/8` / `::1`. Needed to print to the mock printer on the same PC. |
| `--allow-any-usb-path` | `false` | Permit USB paths outside `/dev/`. Testing only. |
| `--dedupe-capacity` | `1024` | Maximum remembered job ids in the LRU. |
| `--dedupe-ttl` | `5m` | Dedupe window for a printed job id. |
| `--timeout` | `3s` | TCP/USB write timeout. |
| `--mock-printer` | `false` | Start mock TCP printers on ports `9101`, `9102`, `9103`. |
| `--mock-host` | `127.0.0.1` | Bind host for mock printers. |
| `--mock-ports` | `9101,9102,9103` | Comma-separated mock printer ports. |
| `--mock-fault` | empty | Initial faults, e.g. `9102=offline,9103=paper_out`. |
| `--version` | | Print version and exit. |

### Default allowed origins

`http://localhost:5173`, `http://localhost:5174`, `http://127.0.0.1:5173`,
`http://127.0.0.1:5174`, `http://selarasa:5173`, `http://selarasa:5174`.
Add production POS/BO origins through `--allowed-origins` or
`PRINT_BRIDGE_ALLOWED_ORIGINS`. Origins are matched exactly; wildcard CORS is
never enabled.

## HTTP API

### `GET /health`

No token required. Returns service/version and capability flags, for example
`{"ok":true,"service":"selarasa-print-bridge","version":"1.0.0",...}`.

### `POST /print`

Headers:

| Header | Required | Notes |
|---|---|---|
| `X-Bridge-Token` | yes | Shared token. `Authorization: Bearer <token>` is also accepted. |
| `X-Job-Id` | yes | Server job id used for idempotency. 1–128 characters `[A-Za-z0-9._:-]`. |
| `X-Printer-Connection` | no | `network` (default) or `usb`. |
| `X-Printer-Host` | network | IPv4/IPv6 literal or hostname resolving only to private LAN addresses. |
| `X-Printer-Port` | no | TCP port, default `9100`. |
| `X-Printer-Usb-Path` | usb | Absolute path under `/dev/`, e.g. `/dev/usb/lp0`. |

The body is the raw ESC/POS byte stream (`application/octet-stream`), maximum
**256 KB** (`262144` bytes). The bridge does not embed the token or print data
in logs.

Success response:

```json
{"ok":true,"job_id":"<uuid>","bytes":1234,"target":"tcp:192.168.1.50:9100","deduplicated":false}
```

Repeating a `X-Job-Id` within the LRU TTL returns `200` with
`"deduplicated":true` and does not print again. Failed jobs are not cached, so
the POS can retry with the same job id.

Error response: `{"ok":false,"code":"...","message":"..."}`.

| Status | Code | Meaning |
|---|---|---|
| `400` | `invalid_job_id`, `invalid_target`, `empty_payload`, `invalid_body` | Malformed request. |
| `401` | `unauthorized` | Missing/wrong token. |
| `403` | `origin_not_allowed`, `forbidden_target` | Disallowed browser origin or printer outside the private LAN / `/dev` policy. |
| `413` | `payload_too_large` | Body exceeds 256 KB. |
| `502` | `printer_error` | TCP/USB printer unreachable or write failed. |

### Browser CORS and Private Network Access

- Only exact origins from `--allowed-origins` get
  `Access-Control-Allow-Origin`. Any other origin is rejected with `403`.
- `OPTIONS` preflight is handled before routing and returns `204` with
  `Access-Control-Allow-Methods: GET, POST, OPTIONS`,
  `Access-Control-Allow-Headers` for the bridge headers, and `Max-Age: 600`.
- When the browser sends `Access-Control-Request-Private-Network: true`, the
  preflight replies `Access-Control-Allow-Private-Network: true` (and
  `Access-Control-Allow-Local-Network: true` for newer Chrome builds) so the
  public HTTPS POS page can reach `http://127.0.0.1:9199`.

### Printer target security (SSRF guard)

Network targets are validated before dialing and again resolved to all A/AAAA
records. Only RFC 1918 IPv4 (`10/8`, `172.16/12`, `192.168/16`) and IPv6 ULA
(`fc00::/7`) are accepted. Public IPs, link-local/metadata addresses
(`169.254.0.0/16`, `fe80::/10`), multicast, and unspecified addresses are
rejected with `403 forbidden_target`. Loopback (`127.0.0.0/8`, `::1`) is
rejected by default and accepted only with `--allow-loopback` (used for the
mock printer on `127.0.0.1`).

USB paths must be absolute, canonical (no `..`), and under `/dev/` unless
`--allow-any-usb-path` is set for tests.

## Mock printer

For local development, demos, and E2E tests:

```bash
go run . --token dev-token --allow-loopback --mock-printer
```

This starts three raw TCP "printers" on `127.0.0.1:9101`, `9102`, and `9103`.
Any ESC/POS stream written to those ports is decoded into lines plus
`init`, `cut`, and `drawer_pulse` flags. The mock ignores data when its fault
is `paper_out` and stops listening (so the bridge gets a real connection
refused) when its fault is `offline`.

Control API (token required):

- `GET /mock/printers` — snapshots: port, fault, listening, received jobs with
  decoded receipt content.
- `POST /mock/printers/{port}/fault` — JSON body `{"fault":"none"}`,
  `{"fault":"offline"}`, or `{"fault":"paper_out"}` (also accepts
  `{"offline":true}` / `{"paper_out":true}`).

Initial faults can also be set at startup, e.g.
`--mock-fault 9102=offline,9103=paper_out`.

## Local verification

```bash
cd tools/print-bridge
gofmt -l .
go test ./...
go test -race ./...
go vet ./...
go build ./...
```

## Troubleshooting

- **`401 unauthorized`** — POS local token and bridge `--token` differ.
- **`403 origin_not_allowed`** — add the exact POS/BO origin to
  `--allowed-origins`.
- **`403 forbidden_target` for `127.0.0.1`** — add `--allow-loopback` only when
  intentionally targeting the mock printer/local service.
- **`502 printer_error`** — printer is off, not on the LAN, wrong TCP port, or
  USB device path is wrong/permission denied.
- **Firewall** — the HTTP listen address should stay `127.0.0.1`; only outbound
  access from the bridge PC to the printer's LAN IP on port 9100 is needed.
