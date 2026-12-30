---
title: 'Security model and production hardening'
h1: Security
publishedAt: '2026-09-04 20:00'
parentPage: installation
toc: true
---

Pushword gives editors broad control over rendering, so the trust boundary is: an
account carrying `ROLE_EDITOR` is a trusted code author, not an untrusted contributor.

## Trusted editorial content

Editorial Markdown accepts raw HTML, and the editorial Twig filter is not sandboxed —
sites rely on it for galleries, includes, page lists, forms, encrypted email addresses
and more. An editor can therefore create persistent XSS and call exposed Twig functions
with the PHP process's authority. Grant `ROLE_EDITOR` only to people who could otherwise
edit templates or deploy code, and never put untrusted user-generated content in
editorial fields. Uploaded SVG files are served with a sandboxed Content Security Policy
and MIME sniffing disabled.

## Accounts and sessions

- An unattended production install creates a random temporary super-administrator
  password, prints it once, and requires its replacement before any administration
  role becomes usable. The documented `admin@example.tld` / `p@ssword` credential is
  retained only for development installs.
- Remember-me is opt-in, lasts up to one year (an accepted trade-off), and is
  invalidated by revoking the account or changing the application secret.
- Session-authenticated responses use `Cache-Control: private, no-store`, so the Back button
  cannot show them after logout. Routes declared `stateless` are skipped — reading the
  user there would touch the session — so they keep the headers their controller set.
- Logout sends no `Clear-Site-Data: "cache"` header: Chrome scans its whole disk cache before
  following the redirect, which takes over ten seconds on a large one.
- Logout accepts GET. The resulting logout CSRF can only end the current session —
  an accepted trade-off.
- [Impersonation](/authentication#impersonation) starts and ends through a dedicated
  POST route with a CSRF token. Changes are recorded under the impersonated account's name.
- Nothing prevents deleting or demoting the last super administrator. Recover with
  `php bin/console pw:user:create`.

## API tokens

Send API bearer tokens only over TLS and revoke them after suspected exposure. Named
tokens have an expiry, a last-use record and explicit permissions. The database holds
their SHA-256 hashes. A full-access named token can act through the admin with the
owner's current permissions. See [named API tokens](/extension/api#named-tokens).

Legacy tokens are stored in clear text and inherit the account's rights. Treat the
database and backups that contain legacy tokens as credential material. Flat lock,
unlock and status require the owner to hold `ROLE_EDITOR`.

## Production runtime

Run production with `APP_ENV=prod` and `APP_DEBUG=0`. The Symfony profiler and the
development `phpinfo` page exist in development only; never expose a development
instance on a production network.

The Docker configuration sets `expose_php=Off` (no `X-Powered-By` header). Elsewhere,
set it in the web SAPI's PHP configuration — a reverse proxy alone does not cover direct
access to the application server.

External link checks reject loopback, private, link-local and reserved networks,
including after DNS resolution, and retain normal TLS certificate and hostname
verification. Keep TLS verification enabled in any replacement HTTP client.

Symfony logs HTTP exceptions below 500 at warning level. For client errors that drive
an operational alert, match the relevant exception or status explicitly in the site's
logging configuration.

## Automated checks

The repository security workflow runs CodeQL SAST for JavaScript, Semgrep SAST for PHP,
Composer and JavaScript dependency audits, a repository secret scan, and an SPDX SBOM
build. The Docker workflow also scans the production image for high and critical
vulnerabilities on relevant changes and every week.

The JavaScript audit blocks high and critical findings, with two exceptions limited to
listed dependency paths through build, test and lint tools that only receive
repository-controlled file patterns:

- [GHSA-vfj7-8cjw-p6xm](https://github.com/advisories/GHSA-vfj7-8cjw-p6xm) (`braces`,
  through `vite-plugin-static-copy` and `vite-plugin-symfony`): no patched release
  exists. Remove it once upstream ships a fix.
- [GHSA-fc5q-39xc-vjpf](https://github.com/advisories/GHSA-fc5q-39xc-vjpf)
  (`picomatch`, through Vite, Vitest, typescript-eslint and Sass file watching): disputed
  by the maintainer and revoked by Snyk, still listed by GitHub. Remove it when GitHub
  withdraws the advisory or the installed versions stop being flagged.

Both stay visible in the output; other paths, advisories and critical findings still
fail. The allowlists live in `.github/scripts/js-audit.jq`.
