# Webhook Server Details

**Better Discord notifications for your [Pelican Panel](https://pelican.dev) servers.**

Out of the box, Pelican's webhooks leave a lot out. You can't show a new server's IP and port, its node name, or its owner. "Installation complete" is missing from the event list. Suspensions and reinstalls have no event of their own. And some messages fail to send at all. This plugin fixes all of that.

It's built to go with [JoanFo1456/discord-webhooks](https://github.com/JoanFo1456/discord-webhooks), the plugin that adds Discord as a webhook type.

---

## ✨ What you get

| | Without this plugin | With it |
|---|---|---|
| 🌐 **IP:Port** on a new server | shows the placeholder text | now shows up |
| 🖥️ **Node** | a number like `2` | the node's name |
| 👤 **Owner** | a number like `4` | the owner's username |
| ✅ **Install complete** event | missing from the event list | back in the list |
| ⏸️ **Suspended / unsuspended** | only a general "server updated" event | their own events |
| 🔄 **Reinstall started** | only a general "server updated" event | its own event |
| ▶️ **Server started / stopped** | no event at all | their own events, with the reason it stopped |
| 💥 **Server crashed** | no event at all | its own event, with exit code, out-of-memory flag and the last console lines |
| ⚠️ **Messages with `{{event}}`, quotes or line breaks** | Discord rejects them (error 400) | sent normally |
| ☑️ **Yes/no values** | `1` or blank | `true` / `false` |

---

## 📦 Installing

1. Download **`webhook-server-details.zip`** from the [latest release](../../releases/latest).
2. In your panel, go to **Admin → Plugins**, import the zip, and click **Install**.
3. Restart the queue worker so it picks up the plugin. **No SSH?** Go to **Admin → Settings** and click **Save**, even with no changes. Saving settings restarts the queue worker. With SSH:
   ```bash
   php artisan queue:restart
   ```

**Updating:** import the new zip over the old one, use the plugin's **Update / Reinstall** action, then restart the queue worker again.

> ⚠️ **Don't skip the restart.** Discord messages are built by the queue worker, which keeps running the old code until it restarts. Skip it and the new events still fire, but messages with `{{event}}` or line breaks fail with error 400.

> 💬 A **"Could not install yarn dependencies"** warning in the log during install is harmless. The panel tries to build front-end assets for every plugin. This one has none.

> You also need [JoanFo1456/discord-webhooks](https://github.com/JoanFo1456/discord-webhooks) installed to send to Discord. Everything except the message-sending fix also works with Regular (non-Discord) webhooks.

---

## 🚀 Quick start: a "Server Suspended" message

1. Go to **Admin → Webhooks → New Webhook** and paste your Discord webhook URL.
2. On the **Events** tab, tick **`event: Server\Suspended`**.
3. On the **Payload** tab, add an embed:

   | Setting | Value |
   |---|---|
   | Title | `Server Suspended` |
   | Description | `A server has been suspended.` |
   | Footer | `{{event}}` |

   Then add these fields:

   | Name | Value |
   |---|---|
   | Server Name | `{{data.name}}` |
   | Server ID | `{{data.uuid_short}}` |
   | Owner | `{{data.user.username}}` |
   | Node | `{{data.node.name}}` |
   | IP:Port | `{{data.allocation.ip}}:{{data.allocation.port}}` |

4. Save, then suspend a test server. 🎉

For ready-to-paste embeds for every event, see **[`discord-webhook-values.txt`](discord-webhook-values.txt)**.

---

## 📋 Which event should I use?

| I want a message when… | Tick this event |
|---|---|
| a server is created | `created: Server` |
| a server finishes installing (or reinstalling) | `event: Server\Installed` |
| a reinstall starts | `event: Server\ReinstallStarted` |
| a server is suspended | `event: Server\Suspended` |
| a suspension is lifted | `event: Server\Unsuspended` |
| a server is deleted | `deleted: Server` |
| a server comes online | `event: Server\Started` |
| a server goes offline | `event: Server\Stopped` |
| a server crashes | `event: Server\Crashed` |
| a backup finishes | `event: Server\BackupCompleted` |
| a subuser is added / removed | `event: Server\SubUserAdded` / `SubUserRemoved` |

💡 For reinstalls, pair **ReinstallStarted** with **Installed** to get a "started" message and a "finished" message.

### ⚡ About the power and crash events

- **Started** fires when a server reaches *running*. **Stopped** fires when it reaches *offline*, whatever the cause. `{{data.power.reason}}` tells you why:
  - `Stopped`: someone stopped, restarted or killed it
  - `Exited on its own`: the process ended by itself, either a crash or someone typing `stop` in the console
  - `Failed to start`: it went offline while still starting up
- **Crashed** comes from Wings' own crash detection, so it follows Wings' rules. By default Wings counts **any** exit it didn't cause as a crash, even a clean one like typing `stop` in the console. Wings sends these in batches (every 60 seconds by default), so the crash message can arrive **after** the "Started" message from the automatic restart.
- If a server crashes again within Wings' crash timeout (60 seconds by default), Wings doesn't restart it or report a crash. You'll only get **Stopped** with `Exited on its own`.
- **Restarting** a server sends both **Stopped** and **Started**. When Wings itself restarts, it can send **Started** for every server that comes back up.
- These events are busy. If you only care about problems, use **Crashed**, plus **Stopped** with the reason shown.

---

## 🧩 Writing your message: the `{{values}}`

Everything about the server sits under `data`. Pick your starting point from the event:

| Event | Start with | Example |
|---|---|---|
| `created`, `updated` or `deleted: Server` | `data.` | `{{data.name}}` |
| `Server\Suspended`, `Unsuspended`, `ReinstallStarted` | `data.` | `{{data.name}}` |
| `Server\Installed` | `data.server.` | `{{data.server.name}}` |

### Handy values

Examples use `data.`. For **Installed**, use `data.server.` instead.

| Shows | Value |
|---|---|
| Server name | `{{data.name}}` |
| Short ID | `{{data.uuid_short}}` |
| IP and port | `{{data.allocation.ip}}:{{data.allocation.port}}` |
| IP alias | `{{data.allocation.ip_alias}}` |
| Node name | `{{data.node.name}}` |
| Owner username | `{{data.user.username}}` |
| Owner email | `{{data.user.email}}` |
| Memory / disk | `{{data.memory}} MB` / `{{data.disk}} MB` |
| CPU limit | `{{data.cpu}}%` |
| Docker image | `{{data.image}}` |
| Description | `{{data.description}}` |
| Event name | `{{event}}` (no `data.`) |
| Time | `{{timestamp}}` (no `data.`) |

**Started / Stopped also have:**

| Shows | Value |
|---|---|
| Why it stopped | `{{data.power.reason}}` |
| New state | `{{data.power.state}}` |
| Previous state | `{{data.power.previous_state}}` |
| Was it asked for? | `{{data.power.requested}}` → `true` / `false` |

**Crashed also has:**

| Shows | Value |
|---|---|
| Reason | `{{data.crash.reason}}` → `Out of memory` or `Exit code 1` |
| Exit code | `{{data.crash.exit_code}}` |
| Out of memory? | `{{data.crash.oom_killed}}` → `true` / `false` |
| Last console lines (code block) | `{{data.crash.logs_block}}` |
| Last console lines (plain) | `{{data.crash.logs}}` |

**Installed also has:**

| Shows | Value |
|---|---|
| Install worked? | `{{data.successful}}` → `true` / `false` |
| First install? | `{{data.initialInstall}}` → `true` / `false` |

---

## 🛠️ Troubleshooting

**My message shows `data.name` instead of the server's name.**
- **Testing with the Preview or Test button?** Those use built-in sample data that doesn't match real events, so values won't fill in there. Test with a real server instead.
- **Is the starting point right for the event?** Check the table above: Installed uses `data.server.`, everything else uses `data.`.
- **Typo?** Any value the panel can't find is shown as its own name.

**My IP shows as `0.0.0.0`.**
Your allocations listen on every address. Set an alias on the node's allocations and use `{{data.allocation.ip_alias}}`.

**A field shows `-`.**
That value was empty, for example a server with no description. The plugin puts `-` there because Discord rejects any message with an empty field.

**Messages fail with error 400 right after installing or updating.**
The queue worker is still running the old code. Restart it: **Admin → Settings → Save**, or `php artisan queue:restart`.

**Nothing arrives at all.**
1. Did you restart the queue worker after installing or updating (**Admin → Settings → Save**)?
2. Is the plugin enabled under **Admin → Plugins**?
3. Check **Panel Logs** for `Webhook #… delivery … failed`. Just above it, this plugin logs Discord's own reason, as `Webhook #…: Discord refused the message (HTTP 400): …`. The reason names the part Discord refused, for example `embeds.0.fields.2.name`, which is embed 1, field 3, its name. A `401` or `404` means the webhook URL is wrong; copy it again from Discord.

**I never get a Crashed message.**
Crash detection is set per node in Wings' `config.yml`, not in the panel. It's on by default. Wings skips a crash within 60 seconds of the last one, and messages can take up to a minute to arrive.

**Typing `stop` in the console sends a Crashed message.**
That's Wings' default. To count only real crashes (a non-zero exit code or out of memory), set this in the node's Wings `config.yml` and restart Wings:
```yaml
system:
  crash_detection:
    detect_clean_exit_as_crash: false
```

**The crash log only shows two lines.**
Wings only sends 2 lines by default. Raise it in the node's Wings `config.yml` and restart Wings:
```yaml
system:
  crash_detection_activity_lines: 15
```

**`event: Server\Installed` isn't in the event list.**
Make sure the plugin is installed and enabled. If it still doesn't appear, run `php artisan optimize:clear`.

---

## 🔒 Privacy note

For server events, the plugin adds the server's node and owner to the data that webhooks receive. The panel keeps secrets out: the node's daemon token, user passwords and 2FA data are never included. The **owner's email** and the **node's address** are included, though. That only matters if you also send these events to a Regular webhook pointing somewhere you don't control.

---

<details>
<summary><strong>🔧 How it works (for the curious)</strong></summary>

**Server details.** The panel builds webhook data from the server record and only includes related records that are already loaded. When a server is first created, nothing is loaded, so the allocation, node and owner are missing. The plugin listens for the exact server events (`eloquent.created: App\Models\Server` and so on, plus `Server\Installed`). Laravel runs exact-name listeners before wildcard ones, and the panel's webhook dispatcher listens on wildcards, so the plugin loads those records onto the server just before the webhook reads it.

**Missing events.** Since panel PR #2377, the global event picker only lists server events from `App\Models\Server`, which drops the `App\Events\Server\*` classes. The plugin adds them back through the panel's `global:webhook.events` hook. The form and the API both validate against that list.

**Suspend, unsuspend and reinstall events.** These only show up as `updated: Server`, which also fires on every other edit. When a server's `status` actually changes, the plugin dispatches `App\Events\Server\Suspended`, `Unsuspended` or `ReinstallStarted` as a plain event name with the server as its data. The panel's `App\Events\*` listener sends them like any other event. If the panel ever adds its own class with one of these names, you'd get duplicate messages.

**Power events.** Wings sends every power-state change to the panel as `POST /api/remote/servers/{uuid}/container/status` with `previous_state` and `new_state`. The panel only caches it. The plugin listens for Laravel's `RequestHandled` event and, after a successful status request, dispatches `App\Events\Server\Started` or `Stopped` with the server's fields plus `power.*`.

**Crash event.** Wings logs a `server:crashed` activity (exit code, OOM flag, last console lines) and sends it with its next activity batch. Once the panel has stored it and linked it to the server, it fires `ActivityLogged`. The plugin catches that and dispatches `App\Events\Server\Crashed` with the server's fields plus `crash.*`. The log is trimmed to its last ~1,000 characters so it fits in a Discord field.

**Safe Discord values.** The Discord plugin fills `{{values}}` by search-and-replace on the message's JSON text without escaping. A backslash (every `event: Server\…` name), a double quote or a line break makes the JSON invalid, so an empty message is sent and Discord answers 400. The plugin swaps in a subclass of the Discord plugin's own webhook type that fills each value separately, cuts anything over Discord's length limits, then lets the original finish the message. If Discord refuses a message, the plugin logs Discord's reason (never the webhook URL, which contains a secret token) (timestamps, flags, delivery, retries). The panel keeps whichever type registers first under an id, so the swap happens in an `app->booted()` callback. It only happens if `JoanFo\DiscordWebhooks\Schemas\DiscordSchema` is the registered type. Otherwise nothing changes.

</details>

<details>
<summary><strong>📤 Releasing a new version (maintainers)</strong></summary>

1. Bump `version` in `plugin.json` and commit.
2. Optionally add release notes at `.github/release-notes/vX.Y.Z.md`.
3. On GitHub, go to **Releases → Draft a new release**, create a tag matching the version (for example `v1.3.0`), and publish.
4. The workflow checks that the tag matches `plugin.json`, then builds `webhook-server-details.zip` and attaches it to the release.

Pushing a tag from the command line (`git push origin v1.3.0`) works too: the workflow creates the release itself.

</details>

---

**Compatibility:** Pelican Panel 1.0 (tested against main, December 2026) · PHP 8.4 · **Licence:** [MIT](LICENSE)
