# Security policy

## Supported versions

Security fixes go into the latest 2.x release. Older 2.x releases and
the 1.x line do not receive fixes; please upgrade to the newest tag.

## Reporting a vulnerability

Please report security issues privately, not as a public issue or pull
request:

1. Open the repository's **Security** tab on GitHub.
2. Choose **Report a vulnerability** and describe the problem.

Useful details: the affected version, the deployment (web server, PHP
version, Docker or not), steps to reproduce, and the impact you see.

You can expect a first reply within a few days. Once a fix is released,
the report is credited in the changelog unless you prefer otherwise.

## Scope notes

- The editor has no roles: every editor account is a full
  administrator. Findings that need a valid editor login are still
  welcome, since a login must never lead to code execution on the
  server.
- `docs/demo.md` documents a default password for the local Docker
  demo. That credential is public on purpose and is meant for local
  use only; change it before exposing a container.
