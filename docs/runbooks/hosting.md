# What the web server must send

**There is no such server yet.** Nothing is published, and the host is not chosen. This page is what the web server in front of the staff web application must do on the day it is set up. The values were tried on a developer machine only, as said at the end.

The staff application (Flutter web) and the API share one origin: the web server gives the files of the application, and passes `/api/` on to Laravel. So the API allows no other origin (`backend/config/cors.php`), and none may be added here either.

## Build

```sh
flutter build web --release --no-web-resources-cdn --csp
```

- Without `--no-web-resources-cdn` the application loads its drawing engine (CanvasKit) and the font Roboto from Google at each start. That tells an outsider who works when, and with the policy below the application does not start at all.
- `--csp` keeps the compiler from producing code that makes code while it runs.
- **The Arabic font must be a file of the application**, declared in `pubspec.yaml` and set in the theme. For letters that no font of its own has, Flutter asks `fonts.gstatic.com`. The policy stops that, and the letters then show as empty boxes. This also happens to a rare sign that somebody types in a name.

## Headers of the application

For every file, also for error pages:

```
Content-Security-Policy: default-src 'none'; script-src 'self' 'wasm-unsafe-eval'; style-src 'self' 'unsafe-inline'; img-src 'self'; connect-src 'self'; manifest-src 'self'; base-uri 'self'; form-action 'none'; frame-ancestors 'none'; require-trusted-types-for 'script'; trusted-types flutter-js flutter-engine
X-Content-Type-Options: nosniff
X-Frame-Options: DENY
Referrer-Policy: no-referrer
Cross-Origin-Opener-Policy: same-origin
Cross-Origin-Resource-Policy: same-origin
Permissions-Policy: camera=(), geolocation=(), microphone=(), payment=(), usb=()
Strict-Transport-Security: max-age=31536000
```

The policy is one line. Why it is as it is:

| Part | Why |
|---|---|
| `'wasm-unsafe-eval'` | CanvasKit is WebAssembly, and without this the page stays empty. It does not allow `eval` of JavaScript. Never add `'unsafe-eval'`. |
| `style-src 'unsafe-inline'` | Flutter puts two `<style>` elements into the page. Their hashes work instead, but can change with every Flutter version. Scripts have no such exception, and must not get one. |
| `connect-src 'self'` | the API, and also the fonts and the engine, which Flutter fetches. No `font-src` is needed. |
| `trusted-types` | only the two names that Flutter uses may load a script |
| `frame-ancestors`, `X-Frame-Options` | nobody can put the application into their own page and catch the clicks |

Add something only when a screen needs it, and only that. Pictures that a person chooses, for example, will probably need `img-src blob:`.

`Strict-Transport-Security` belongs to HTTPS only. Begin with `max-age=300` and raise it when everything has worked for some days: a browser that has seen it opens the site no other way until the time is over.

## Headers of the API

Laravel already sends `Cache-Control: no-store`. The web server adds to `/api/`:

```
Content-Security-Policy: default-src 'none'; frame-ancestors 'none'
X-Content-Type-Options: nosniff
Referrer-Policy: no-referrer
Strict-Transport-Security: max-age=31536000
```

It must not add any `Access-Control-Allow-*` header.

## The client's address

Laravel takes the address of the connection as that of the client, and trusts no forwarded header. The limits count by it, and the audit keeps it. So the real address must arrive:

- best with FastCGI (PHP-FPM), where the web server gives it as `REMOTE_ADDR`
- or, if the web server passes requests on over HTTP, by naming that one proxy in `trustProxies` in `backend/bootstrap/app.php`. It must overwrite `X-Forwarded-For` and not add to what the client sent. Never trust `*`: then everyone can write any address there.

Otherwise everybody has the address of the proxy: they share one limit, so a single person can lock all others out of signing in, and the audit names the wrong address. Check it on the day: sign in from outside, and look at `ip` in the newest entry of `audit_logs`.

The same goes for a service in front of the web server, such as a CDN: then the web server itself must first take the address from it, and only from it.

**`/api/v1/ready` must not be reachable from outside.** The rule for the web server is in [backup-restore.md](backup-restore.md), under «من يستطيع أن يسأل».

## Files

- Types: `.js` and `.mjs` as `text/javascript`, `.wasm` as `application/wasm`. With `nosniff`, a script of another type is refused.
- `Cache-Control: no-cache` for all files of the application. Their names stay the same from one version to the next, so a browser that does not ask again could mix two versions.
- An unknown address under `/api/` must reach Laravel and never get `index.html`.
- Do not publish `*.map` and `*.symbols`.

## What was tried, and what was not

Tried on 2026-12-29 with Flutter 3.50.4, a small sample application (Arabic text, two fields with autofill, a password, a request to the API, copying) and headless Chromium. With the policy and the headers above, except the last one, it ran without a violation and without a request to another host, both as the build above and with `--wasm`. Without the CDN option, without `'wasm-unsafe-eval'` and without an Arabic font it failed as described.

`--wasm` ran in one thread. With several threads it also needs `Cross-Origin-Embedder-Policy: require-corp`, and `blob:` in `script-src` and `worker-src`, which weakens the policy. So the build above does without it.

**Not tried:**

- the real staff application, which does not exist yet
- Firefox, Safari and Edge
- HTTPS, and with it `Strict-Transport-Security`
- a real web server: the headers came from a small test program
- the headers of the API
- the client's address through a web server
- the types, the caching and the unknown addresses under "Files", apart from the right types themselves
- saving a password in a real browser's password manager
