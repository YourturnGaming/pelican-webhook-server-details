<?php

namespace Austin\WebhookServerDetails\Providers;

use App\Enums\ServerState;
use App\Events\ActivityLogged;
use App\Events\Server\Installed;
use App\Extensions\Webhooks\WebhookTypeService;
use App\Models\Server;
use Austin\WebhookServerDetails\Webhooks\SafeDiscordSchema;
use BackedEnum;
use Illuminate\Foundation\Http\Events\RequestHandled;
use Illuminate\Support\Facades\Log;
use Throwable;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;

/**
 * 1. Webhook details: the panel builds webhook data from Server::toArray(), which only
 *    includes relations that are already loaded. On "created: Server" nothing is loaded,
 *    so the allocation, node and owner never reach the webhook. These listeners are
 *    registered for the exact event names; Laravel runs exact listeners before wildcard
 *    ones, and the panel's webhook dispatcher listens on wildcards ("eloquent.created*",
 *    "App\Events\*"), so the relations are loaded before the webhook data is built.
 *    Secrets stay out: Node hides its daemon token and User hides its password,
 *    remember token, MFA secrets and OAuth data from toArray().
 *
 * 2. Event picker: the admin picker only keeps server events from App\Models\Server, so
 *    the App\Events\Server\* classes (Installed and friends) were dropped and failed
 *    validation. The "global:webhook.events" hook adds them back.
 *
 * 3. Status events: suspending, unsuspending and reinstalling only show up as
 *    "updated: Server", which also fires on every other edit. When the status actually
 *    changes, a dedicated event is dispatched as a plain string name under App\Events\,
 *    which the panel's wildcard webhook listener picks up with the server as its data.
 *
 * 4. Power events: Wings reports every power-state change to the panel by POSTing
 *    {previous_state, new_state} to /api/remote/servers/{uuid}/container/status. The
 *    panel only caches it. After that request is handled, Server\Started (now running)
 *    or Server\Stopped (now offline) is dispatched with the server's fields plus
 *    data.power.*.
 *
 * 5. Crash event: when Wings decides a server crashed (non-zero exit or out of memory,
 *    crash detection on, not a repeat within its timeout) it logs a "server:crashed"
 *    activity with the exit code, OOM flag and last console lines, and sends it with its
 *    next activity batch (every 60 s by default). When the panel stores it, Server\Crashed
 *    is dispatched with the server's fields plus data.crash.*.
 *
 * 6. Safe Discord values: if JoanFo's Discord webhooks plugin is installed, its type is
 *    swapped for SafeDiscordSchema, which fills {{variables}} without breaking the JSON.
 *    The panel keeps whichever type registers first, so the swap happens once every
 *    provider has booted. If anything doesn't look as expected, it's left alone.
 */
class WebhookServerDetailsProvider extends ServiceProvider
{
    private const RELATIONS = ['allocation', 'node', 'user'];

    public const EVENT_SUSPENDED = 'App\Events\Server\Suspended';

    public const EVENT_UNSUSPENDED = 'App\Events\Server\Unsuspended';

    public const EVENT_REINSTALL_STARTED = 'App\Events\Server\ReinstallStarted';

    public const EVENT_STARTED = 'App\Events\Server\Started';

    public const EVENT_STOPPED = 'App\Events\Server\Stopped';

    public const EVENT_CRASHED = 'App\Events\Server\Crashed';

    /** Room left for the console log in a Discord field (1024 max) after a code block. */
    private const CRASH_LOG_CHARS = 1000;

    private const SERVER_EVENTS = [
        'App\Events\Server\Installed',
        'App\Events\Server\BackupCompleted',
        'App\Events\Server\SubUserAdded',
        'App\Events\Server\SubUserRemoved',
        self::EVENT_SUSPENDED,
        self::EVENT_UNSUSPENDED,
        self::EVENT_REINSTALL_STARTED,
        self::EVENT_STARTED,
        self::EVENT_STOPPED,
        self::EVENT_CRASHED,
    ];

    public function boot(): void
    {
        $load = static function (mixed $server): void {
            if ($server instanceof Server) {
                $server->loadMissing(self::RELATIONS);
            }
        };

        foreach (['created', 'updated', 'deleted'] as $action) {
            Event::listen("eloquent.$action: " . Server::class, $load);
        }

        Event::listen(Installed::class, static function (Installed $event) use ($load): void {
            $load($event->server);
        });

        // Registered after the loader above, so the relations are already on the server.
        Event::listen('eloquent.updated: ' . Server::class, static function (mixed $server): void {
            if (!$server instanceof Server || !$server->wasChanged('status')) {
                return;
            }

            $old = self::stateValue($server->getOriginal('status'));
            $new = self::stateValue($server->status);

            $event = match (true) {
                $new === ServerState::Suspended->value && $old !== ServerState::Suspended->value => self::EVENT_SUSPENDED,
                $old === ServerState::Suspended->value && $new !== ServerState::Suspended->value => self::EVENT_UNSUSPENDED,
                $new === ServerState::Installing->value => self::EVENT_REINSTALL_STARTED,
                default => null,
            };

            if ($event !== null) {
                Event::dispatch($event, [$server]);
            }
        });

        Event::listen(RequestHandled::class, static function (RequestHandled $handled): void {
            try {
                self::handlePowerStateChange($handled);
            } catch (Throwable $exception) {
                Log::warning('webhook-server-details: power event skipped: ' . $exception->getMessage());
            }
        });

        Event::listen(ActivityLogged::class, static function (ActivityLogged $logged): void {
            try {
                self::handleCrash($logged);
            } catch (Throwable $exception) {
                Log::warning('webhook-server-details: crash event skipped: ' . $exception->getMessage());
            }
        });

        $this->app->booted(static function (): void {
            self::useSafeDiscordSchema();
        });

        Event::listen('global:webhook.events', static function (array &$events): void {
            foreach (self::SERVER_EVENTS as $event) {
                if (!in_array($event, $events, true)) {
                    $events[] = $event;
                }
            }
        });
    }

    private static function handlePowerStateChange(RequestHandled $handled): void
    {
        $request = $handled->request;

        if (!$request->isMethod('post') || !$request->is('api/remote/servers/*/container/status')) {
            return;
        }

        if ($handled->response->getStatusCode() >= 300) {
            return;
        }

        $server = $request->route('server');
        if (!$server instanceof Server) {
            return;
        }

        $previous = (string) $request->json('data.previous_state', '');
        $state = (string) $request->json('data.new_state', '');

        if ($state === $previous) {
            return;
        }

        $event = match ($state) {
            'running' => self::EVENT_STARTED,
            'offline' => self::EVENT_STOPPED,
            default => null,
        };

        if ($event === null) {
            return;
        }

        $reason = match (true) {
            $event === self::EVENT_STARTED => 'Started',
            $previous === 'stopping' => 'Stopped',
            $previous === 'starting' => 'Failed to start',
            default => 'Exited on its own',
        };

        self::dispatchForServer($event, $server, ['power' => [
            'state' => $state,
            'previous_state' => $previous,
            'reason' => $reason,
            'requested' => $event === self::EVENT_STARTED || $previous === 'stopping',
        ]]);
    }

    private static function handleCrash(ActivityLogged $logged): void
    {
        if (!$logged->is('server:crashed')) {
            return;
        }

        $subject = $logged->model->subjects
            ->firstWhere('subject_type', (new Server())->getMorphClass());
        $server = $subject ? Server::query()->find($subject->subject_id) : null;

        if (!$server instanceof Server) {
            return;
        }

        $properties = collect($logged->model->properties);

        $lines = $properties->get('logs');
        $text = is_array($lines) ? implode("\n", array_map('strval', $lines)) : (string) $lines;
        $text = trim(str_replace('```', "'''", $text));

        // Keep the end of the log: that's where the crash is.
        if (mb_strlen($text) > self::CRASH_LOG_CHARS - 10) {
            $text = '…' . mb_substr($text, -(self::CRASH_LOG_CHARS - 11));
        }

        $oom = (bool) $properties->get('oomkilled', false);

        self::dispatchForServer(self::EVENT_CRASHED, $server, ['crash' => [
            'exit_code' => $properties->get('exit_code'),
            'oom_killed' => $oom,
            'reason' => $oom ? 'Out of memory' : 'Exit code ' . $properties->get('exit_code', '?'),
            'logs' => $text,
            'logs_block' => $text === '' ? '' : "```\n" . $text . "\n```",
        ]]);
    }

    /** @param array<string, mixed> $extra */
    private static function dispatchForServer(string $event, Server $server, array $extra): void
    {
        $server->loadMissing(self::RELATIONS);

        // An array payload becomes the webhook's data as-is, so server fields stay at
        // data.<field> like the other server events, with the extras alongside.
        Event::dispatch($event, [array_merge($server->toArray(), $extra)]);
    }

    private static function useSafeDiscordSchema(): void
    {
        $original = 'JoanFo\\DiscordWebhooks\\Schemas\\DiscordSchema';

        try {
            if (!class_exists($original) || !app()->bound(WebhookTypeService::class)) {
                return;
            }

            $service = app(WebhookTypeService::class);
            $current = $service->get('discord');

            // Only replace the exact class this was written against.
            if ($current === null || $current::class !== $original) {
                return;
            }

            $safe = new SafeDiscordSchema();

            // register() keeps the first schema for an id, so replace it in place.
            \Closure::bind(function () use ($safe): void {
                $this->schemas['discord'] = $safe;
            }, $service, WebhookTypeService::class)();
        } catch (Throwable $exception) {
            Log::warning('webhook-server-details: left the Discord webhook type unchanged: ' . $exception->getMessage());
        }
    }

    private static function stateValue(mixed $state): ?string
    {
        return $state instanceof BackedEnum ? (string) $state->value : $state;
    }
}
