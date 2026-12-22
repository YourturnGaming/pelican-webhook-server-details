<?php

namespace Austin\WebhookServerDetails\Webhooks;

use App\Models\WebhookConfiguration;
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
 * Unknown paths still come out as their own name, as in the panel.
 */
class SafeDiscordSchema extends DiscordSchema
{
    private const BLANK_FIELD = '-';

    public function preparePayload(WebhookConfiguration $webhookConfiguration, array $eventData): array
    {
        $template = $webhookConfiguration->payload;

        if (!is_array($template)) {
            return parent::preparePayload($webhookConfiguration, $eventData);
        }

        $filled = $this->fillFields($this->fill($template, $eventData));

        $copy = clone $webhookConfiguration;
        $copy->payload = $filled;

        // Nothing is left to replace, so the parent's own replaceVars() pass is a no-op
        // apart from any {{...}} that a value itself contained.
        return parent::preparePayload($copy, []);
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
