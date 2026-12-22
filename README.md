# Webhook Server Details

A small [Pelican Panel](https://pelican.dev) plugin that makes server webhooks more useful. It's meant to sit alongside a Discord webhooks plugin such as [JoanFo1456/discord-webhooks](https://github.com/JoanFo1456/discord-webhooks), but it changes the event data, so it works with any webhook type.

## What it does

**1. Adds the allocation, node and owner to server webhook data**

The panel builds webhook data from the server record, and it only includes related records that happen to be loaded already. On `created: Server` nothing is loaded yet, so templates can't reach the IP, port, node name or owner. This plugin loads them first, for `created`, `updated` and `deleted: Server` and for `Server\Installed`.

**2. Puts the `App\Events\Server\*` events back in the admin event picker**

Since panel PR #2377, the global webhook picker only lists server events from `App\Models\Server`. That drops `Server\Installed`, `BackupCompleted`, `SubUserAdded` and `SubUserRemoved`, and a webhook that already uses one of them fails validation when you save it. The plugin adds them back through the panel's `global:webhook.events` hook.

**3. Adds suspend, unsuspend and reinstall events**

These only showed up as `updated: Server`, which also fires on every rename and resource change. The plugin fires a dedicated event only when the server's status actually changes:

| Event in the picker | Fires when |
|---|---|
| `event: Server\Suspended` | a server is suspended |
| `event: Server\Unsuspended` | a suspension is lifted |
| `event: Server\ReinstallStarted` | a reinstall begins (admin or user) |

Pair `ReinstallStarted` with `Server\Installed` to get a message when a reinstall starts and another when it finishes.

**4. Makes Discord `{{variables}}` safe** (needs [JoanFo1456/discord-webhooks](https://github.com/JoanFo1456/discord-webhooks))

The Discord plugin pastes values into the message's JSON without escaping them. Anything with a backslash, double quote or line break makes the JSON invalid. That includes every `event: Server\…` name from `{{event}}`, a description with a line break, or a server name with quotes. When that happens, an empty message is sent and Discord rejects it with HTTP 400. This plugin swaps in a subclass of the Discord type that fills each value separately, so nothing can break the JSON. It also:

- shows true/false as `true` / `false` instead of `1` / nothing
- puts `-` in an embed field whose name or value comes out blank, since Discord rejects the whole message over one empty field

If the Discord plugin isn't installed, or its type isn't the class this was written against, the swap is skipped and nothing changes.

## Install

1. Download `webhook-server-details.zip` from the latest [release](../../releases).
2. In the panel, go to **Admin → Plugins**, import the zip, then install it.
3. Restart the queue worker: `php artisan queue:restart`.

To update, import the new zip over the old one, use the plugin's update or reinstall action, then restart the queue worker again.

## Template paths

Every event wraps its data under `data`:

| Event | Path pattern | Example |
|---|---|---|
| `created` / `updated` / `deleted: Server` | `{{data.<field>}}` | `{{data.name}}` |
| `Server\Suspended` / `Unsuspended` / `ReinstallStarted` | `{{data.<field>}}` | `{{data.name}}` |
| `Server\Installed` | `{{data.server.<field>}}` | `{{data.server.name}}` |

`{{event}}` and `{{timestamp}}` work everywhere with no prefix.

Fields this plugin makes available, on top of the server's own:

| What | Path (add `server.` after `data.` for Installed) |
|---|---|
| IP:Port | `{{data.allocation.ip}}:{{data.allocation.port}}` |
| IP alias | `{{data.allocation.ip_alias}}` |
| Node name | `{{data.node.name}}` |
| Node FQDN | `{{data.node.fqdn}}` |
| Owner username | `{{data.user.username}}` |
| Owner email | `{{data.user.email}}` |

See [`discord-webhook-values.txt`](discord-webhook-values.txt) for ready-to-paste Discord embeds.

## Gotchas

- **The preview and Test button won't show these values.** They use the panel's sample data, which has no `data` wrapper, so your paths appear as plain text there. Test with a real throwaway server.
- **The extra details go to every webhook on these events.** Node and user secrets (daemon token, password, MFA data) are hidden by the panel, but the owner's email and the node's FQDN are included. That matters if you also send these events to a Regular (non-Discord) webhook.
- **Event names live under `App\Events\Server\`.** The panel only sends custom events from that namespace. If the panel ever adds its own class with the same name, you'd get duplicate messages.

- **Before 1.3.0, or without the Discord plugin's type swapped in:** values with a backslash, quote or line break break the message, so `{{event}}` can't be used on `event:` webhooks, and true/false come out as `1` / blank.

## How it works

Laravel runs listeners for an exact event name before wildcard listeners. The panel's webhook dispatcher listens on wildcards (`eloquent.created*`, `App\Events\*`), so this plugin's exact-name listeners run first and load the related records onto the same server object the dispatcher then reads.

The status events are dispatched as plain string names (`App\Events\Server\Suspended` and so on) with the server as the payload. The panel's `App\Events\*` wildcard listener treats them like any other custom event.

The panel keeps whichever webhook type registers first under an id, so the safe Discord type is swapped into the panel's type registry in an `app->booted()` callback, after every plugin provider has booted. It extends the Discord plugin's own class and only changes how variables are filled. Timestamps, flags, delivery and retries all stay the plugin's.

## Releasing

1. Bump `version` in `plugin.json` and commit.
2. On GitHub, go to **Releases → Draft a new release**, create a tag matching the version (for example `v1.3.0`) and publish it. Release notes for each version are kept in `.github/release-notes/`.
3. The workflow checks the tag matches `plugin.json`, builds `webhook-server-details.zip` and attaches it to the release.

Pushing a tag from the command line (`git push origin v1.3.0`) also works: the workflow creates the release itself.

## Compatibility

Written against Pelican Panel 1.0 (main branch, December 2026). Requires PHP 8.4, as the panel does.
