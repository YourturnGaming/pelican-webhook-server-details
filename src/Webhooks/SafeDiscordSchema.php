<?php

namespace Austin\WebhookServerDetails\Webhooks;

use App\Models\WebhookConfiguration;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Log;
use JoanFo\DiscordWebhooks\Schemas\DiscordSchema;

/**
 * The Discord plugin fills {{variables}} by running the panel's replaceVars() over the
 * template's JSON text. Values go in unescaped, so anything with a backslash, double
 * quote or line break (every "event: Server\..." name, a description with a new line,
 * a server name with quotes) makes the JSON invalid. The plugin then sends an empty
 * message and Discord rejects it with HTTP 400.
 *
 * This fills the variables string by string on the decoded template instead, so no
 * value can break the JSON, then hands the filled template to the Discord plugin for
 * its usual finishing (timestamps, flags, empty content).
 *
 * Also:
 *  - true/false come out as "true"/"false" instead of "1"/nothing
 *  - an embed field whose name or value ends up blank gets "-", because Discord
 *    rejects the whole message over one empty field
 *  - text longer than Discord's limits is cut short with "…" instead of the whole
 *    message being rejected
 *  - when Discord refuses a message, its reason is written to the panel log next to
 *    the panel's own "delivery failed" line, so it can be read under Panel Logs
 * Unknown paths still come out as their own name, as in the panel.
 */
class SafeDiscordSchema extends DiscordSchema
{
    private const BLANK_FIELD = '-';

    /** Discord's per-part length limits. */
    private const LIMITS = [
        'content' => 2000,
        'username' => 80,
        'thread_name' => 100,
    ];

    private const EMBED_LIMITS = [
        'title' => 256,
        'description' => 4096,
        'author.name' => 256,
        'footer.text' => 2048,
    ];

    private const FIELD_LIMITS = [
        'name' => 256,
        'value' => 1024,
    ];

    public function preparePayload(WebhookConfiguration $webhookConfiguration, array $eventData): array
    {
        $template = $webhookConfiguration->payload;

        if (!is_array($template)) {
            return parent::preparePayload($webhookConfiguration, $eventData);
        }

        $filled = $this->limit($this->fillFields($this->fill($template, $eventData)));

        $copy = clone $webhookConfiguration;
        $copy->payload = $filled;

        // Nothing is left to replace, so the parent's own replaceVars() pass is a no-op
        // apart from any {{...}} that a value itself contained.
        return parent::preparePayload($copy, []);
    }

    public function deliver(WebhookConfiguration $webhookConfiguration, array $payload, array $headers): Response
    {
        $response = parent::deliver($webhookConfiguration, $payload, $headers);

        if ($response->status() >= 400 && $response->status() !== 429) {
            // Discord's reply names the part it refused, e.g. embeds.0.fields.2.value.
            // The webhook URL holds a secret token, so only the id is logged.
            $reason = mb_substr(trim($response->body()), 0, 1500);

            Log::warning(sprintf(
                'Webhook #%d: Discord refused the message (HTTP %d): %s',
                $webhookConfiguration->id,
                $response->status(),
                $reason === '' ? '(no reason given)' : $reason,
            ));
        }

        return $response;
    }

    /**
     * @param  array<mixed, mixed>  $node
     * @param  array<mixed, mixed>  $eventData
     * @return array<mixed, mixed>
     */
    private function fill(array $node, array $eventData): array
    {
        foreach ($node as $key => $value) {
            if (is_array($value)) {
                $node[$key] = $this->fill($value, $eventData);
            } elseif (is_string($value) && str_contains($value, '{{')) {
                $node[$key] = $this->fillString($value, $eventData);
            }
        }

        return $node;
    }

    /** @param  array<mixed, mixed>  $eventData */
    private function fillString(string $subject, array $eventData): string
    {
        $missing = new \stdClass();

        return preg_replace_callback('/{{(.*?)}}/', function (array $matches) use ($eventData, $missing): string {
            $path = trim($matches[1]);
            $value = data_get($eventData, $path, $missing);

            return match (true) {
                $value === $missing => $path,
                $value === null => '',
                is_bool($value) => $value ? 'true' : 'false',
                $value instanceof \BackedEnum => (string) $value->value,
                $value instanceof \UnitEnum => $value->name,
                $value instanceof \DateTimeInterface => $value->format(DATE_ATOM),
                is_scalar($value), $value instanceof \Stringable => (string) $value,
                default => json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) ?: '',
            };
        }, $subject) ?? $subject;
    }

    /**
     * @param  array<mixed, mixed>  $payload
     * @return array<mixed, mixed>
     */
    private function limit(array $payload): array
    {
        foreach (self::LIMITS as $key => $max) {
            $payload = $this->cut($payload, $key, $max);
        }

        if (!isset($payload['embeds']) || !is_array($payload['embeds'])) {
            return $payload;
        }

        foreach ($payload['embeds'] as $e => $embed) {
            if (!is_array($embed)) {
                continue;
            }

            foreach (self::EMBED_LIMITS as $key => $max) {
                $embed = $this->cut($embed, $key, $max);
            }

            if (isset($embed['fields']) && is_array($embed['fields'])) {
                foreach ($embed['fields'] as $f => $field) {
                    if (is_array($field)) {
                        foreach (self::FIELD_LIMITS as $key => $max) {
                            $field = $this->cut($field, $key, $max);
                        }
                        $embed['fields'][$f] = $field;
                    }
                }
            }

            $payload['embeds'][$e] = $embed;
        }

        return $payload;
    }

    /**
     * @param  array<mixed, mixed>  $node
     * @return array<mixed, mixed>
     */
    private function cut(array $node, string $path, int $max): array
    {
        $value = data_get($node, $path);

        if (is_string($value) && mb_strlen($value) > $max) {
            data_set($node, $path, mb_substr($value, 0, $max - 1) . '…');
        }

        return $node;
    }

    /**
     * @param  array<mixed, mixed>  $payload
     * @return array<mixed, mixed>
     */
    private function fillFields(array $payload): array
    {
        if (!isset($payload['embeds']) || !is_array($payload['embeds'])) {
            return $payload;
        }

        foreach ($payload['embeds'] as $e => $embed) {
            if (!is_array($embed) || !isset($embed['fields']) || !is_array($embed['fields'])) {
                continue;
            }

            foreach ($embed['fields'] as $f => $field) {
                if (!is_array($field)) {
                    continue;
                }

                foreach (['name', 'value'] as $part) {
                    if (array_key_exists($part, $field) && trim((string) $field[$part]) === '') {
                        $payload['embeds'][$e]['fields'][$f][$part] = self::BLANK_FIELD;
                    }
                }
            }
        }

        return $payload;
    }
}
