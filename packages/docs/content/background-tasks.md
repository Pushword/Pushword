---
title: 'Background Tasks'
publishedAt: '2026-01-30 15:07'
---

# Background Tasks

These operations run as background tasks so they never block an HTTP request:

- **Image cache generation** (`pw:image:cache`)
- **Image optimization** (`pw:image:optimize`)
- **PDF optimization** (`pw:pdf:optimize`)
- **Static site generation** (`pw:static`)
- **Page scanning** (`pw:page-scan`)
- **Flat file export** (`pw:flat:sync`)

## Execution Modes

Two modes are available, configured via `background_task_handler`:

### Process Mode (default)

Uses `nohup` to spawn background processes with PID-based locking. Works out of the box with no extra setup.

```yaml
# config/packages/pushword.yaml
pushword:
    background_task_handler: process
```

### Messenger Mode

Dispatches tasks onto the Symfony Messenger bus. Suits high-load sites and hosts that restrict process spawning.

```yaml
# config/packages/pushword.yaml
pushword:
    background_task_handler: messenger
```

#### Messenger Setup

1. Install the Messenger component:

```bash
composer require symfony/messenger
```

2. Configure a transport in `config/packages/messenger.yaml`:

```yaml
framework:
    messenger:
        transports:
            async:
                dsn: 'doctrine://default'  # uses your existing database — no Redis needed
        routing:
            'Pushword\Core\BackgroundTask\RunCommandMessage': async
```

> For higher throughput, you can use Redis (`redis://localhost:6379/messages`) or RabbitMQ instead of the Doctrine transport.

3. Run the worker:

```bash
php bin/console messenger:consume async
```

The admin progress screens work the same in both modes.

#### One transport per command

Messenger routes by message class, and every background task shares `RunCommandMessage` — so a single transport serves them first-come. Queue a few thousand thumbnails and the next site generation waits behind all of them.

`background_task_transports` gives a command its own lane. Keys are the command as passed by the dispatching code (`pw:static`, `pw:image:cache`, `pw:page-scan`, `pw:pdf:optimize`, `pw:image:optimize`); anything left out follows the routing above.

```yaml
# config/packages/pushword.yaml
pushword:
    background_task_handler: messenger
    background_task_transports:
        'pw:static': static
```

```yaml
# config/packages/messenger.yaml
framework:
    messenger:
        transports:
            async: { dsn: 'doctrine://default', sign: true }
            static: { dsn: 'doctrine://default?queue_name=static', sign: true }
        routing:
            'Pushword\Core\BackgroundTask\RunCommandMessage': async
```

Then consume the interactive lane with its own worker, so a mass sweep on `async` cannot delay it:

```bash
php bin/console messenger:consume static
```

These transports carry console commands, so enable message signing on them and on
their failure transports. For an existing unsigned queue, drain it before enabling
signing or route new messages to a new signed queue. Use Messenger's inbox for
database-backed handlers that commit their work in the same transaction as the inbox.

#### `queued` vs `running`

A dispatched task that no consumer has picked up yet is reported as `queued` — by the admin screens and by the `status` field of the static-generation and page-scan APIs. It is distinct from `running`: nothing has started, there is no console output yet, and on a busy queue it can stay that way for a long time. Clients polling a `statusUrl` should treat `queued` and `running` alike and keep waiting.

This state only occurs in messenger mode. In process mode a dispatched task is running by the time the request returns.

## Locking Behavior

Commands like `pw:image:cache` use per-file locks to prevent duplicate processing of the same image. When a second instance is triggered for the same file while the first is still running, it skips silently.

### Process Mode

Each upload spawns a separate background process. Different files can run concurrently without blocking each other (per-file locks). Under heavy concurrent load, many simultaneous processes may be spawned.

### Messenger Mode (recommended for production)

Tasks queue on the bus and each worker processes them one at a time, so a burst of uploads cannot exhaust the server.

## Scheduled Commands

Configure commands that run automatically on specific triggers: when a scheduled page becomes published, or on a cron schedule.

```yaml
# config/packages/pushword.yaml
pushword:
    scheduled_commands:
        - { command: 'pw:static {host}', on: 'publish' }
        - { command: 'pw:static', on: 'cron: 0 4 * * *' }
```

Triggers:
- `publish` — runs when a page with a future `publishedAt` date becomes published
- `cron: <expression>` — runs on a cron schedule (e.g., `cron: 0 4 * * *` for daily at 4am)

For `on: publish`, `{host}` is replaced with each affected site's main host. Each site runs once per check, even if several of its pages become published together; aliases and pages with an empty host resolve to their site's main host. For example, `pw:static {host}` regenerates only the sites whose pages became published. Options are preserved, so `pw:static {host} -i` enables incremental generation. Commands without `{host}` keep their existing scope and run once per check.

The first `pw:cron` run initializes its timestamp without dispatching commands. Run it when enabling the trigger, before the next scheduled publication. Subsequent checks look for pages that became published since the previous run.

### With Messenger + Scheduler (recommended)

Everything is automatic — no system cron needed. Install the Scheduler component:

```bash
composer require symfony/scheduler
```

Then consume the Pushword schedule alongside your async transport:

```bash
php bin/console messenger:consume async scheduler_pushword
```

The Pushword schedule checks for publications every five minutes. `scheduler_default` only consumes Symfony's default schedule; it does not consume `scheduler_pushword`. If your worker already consumes `async scheduler_default`, add `scheduler_pushword` to its command and restart the worker. In Messenger mode, also consume the transport used by the dispatched background command (`async`, or its `background_task_transports` override).

### Without Messenger (process mode)

For `on: publish` triggers, set up a system cron to run `pw:cron` periodically:

```cron
*/5 * * * * cd /path/to/project && php bin/console pw:cron
```

For `on: cron:` triggers in process mode, you need to set up the corresponding system crons manually.

## Media Maintenance Commands

### Normalize filenames (`pw:media:normalize-filenames`)

Renames media files to URL-safe slugs. Use `--dry-run` to preview changes.

```bash
php bin/console pw:media:normalize-filenames --dry-run
php bin/console pw:media:normalize-filenames
```

### Clean duplicates (`pw:media:clean-duplicates`)

Detects media entries that share the same file content (SHA-1 hash) and merges them. For each duplicate group, the oldest entry (lowest ID) is kept as canonical. Duplicate filenames are added to the canonical entry's `fileNameHistory` so existing references keep resolving transparently.

Page `mainImage` references are transferred to the canonical entry. Physical files and image cache for removed duplicates are cleaned up automatically.

```bash
# Preview which media would be merged
php bin/console pw:media:clean-duplicates --dry-run

# Merge duplicates
php bin/console pw:media:clean-duplicates
```
