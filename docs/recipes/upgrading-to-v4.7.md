---
eyebrow: 'Docs · Recipes'
lede:    'Bump to v4.7.0, a security release of the core client. Upgrade the daemon and the clients together, restart the daemon, and treat its existing logs as sensitive.'

see_also:
  - { href: './recovery-and-reconnect.md',        meta: '6 min' }
  - { href: '../daemon/security-hardening.md',    meta: '8 min' }
  - { href: 'https://github.com/php-opcua/opcua-client/blob/master/CHANGELOG.md', meta: 'external', label: 'opcua-client CHANGELOG' }

prev: { label: 'Exceptions',                      href: '../reference/exceptions.md' }
next: { label: 'Upgrading to v4.5',               href: './upgrading-to-v4.5.md' }
---

# Upgrading to v4.7

There is no v4.6 of this package: the version follows `php-opcua/opcua-client`.

## Step 1 — Update Composer and restart the daemon

<!-- @code-block language="bash" label="terminal" -->
```bash
composer require php-opcua/opcua-session-manager:^4.7
```
<!-- @endcode-block -->

A running daemon keeps the old code in memory until it restarts. Upgrade the applications that use `ManagedClient` at the same time: an older daemon ignores the new options.

Earlier core versions could write the session authentication token to the logs. Restrict or delete the existing daemon logs.

## Step 2 — Check the connection settings

- `TrustPolicy::Full` requires a CA certificate, the third argument of `setClientCertificate()`.
- A server that asks for an unencrypted password on a `Sign` endpoint is refused. Use `SignAndEncrypt`.
- Responses over 16 MiB are refused. Raise the limit with `setMaxMessageSize()`.

## Step 3 — Check the monitored items

Items created without `monitoringMode` now report data; before, they were created disabled. Each item also gets its own client handle instead of `0`.

## Step 4 — Decide about writes and method calls

After recovering a lost connection the daemon repeats the call that failed. If only the response was lost, a write or a method call can run twice on the server. To prevent it:

<!-- @code-block language="php" label="no repeated writes" -->
```php
$client->setOperationRetries(write: 0, call: 0);
```
<!-- @endcode-block -->
