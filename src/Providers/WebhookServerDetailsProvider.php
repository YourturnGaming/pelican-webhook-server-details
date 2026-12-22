<?php

namespace Austin\WebhookServerDetails\Providers;

use App\Enums\ServerState;
use App\Events\Server\Installed;
use App\Extensions\Webhooks\WebhookTypeService;
use App\Models\Server;
use Austin\WebhookServerDetails\Webhooks\SafeDiscordSchema;
use BackedEnum;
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
 * 4. Safe Discord values: if JoanFo's Discord webhooks plugin is installed, its type is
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

    private const SERVER_EVENTS = [
        'App\Events\Server\Installed',
        'App\Events\Server\BackupCompleted',
        'App\Events\Server\SubUserAdded',
        'App\Events\Server\SubUserRemoved',
        self::EVENT_SUSPENDED,
        self::EVENT_UNSUSPENDED,
        self::EVENT_REINSTALL_STARTED,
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
