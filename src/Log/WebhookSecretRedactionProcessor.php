<?php

// file generated with AI assistance: Claude Code - 2026-11-27 22:08:51 UTC

declare(strict_types=1);

namespace Dmstr\Webhook\Log;

use Monolog\Attribute\AsMonologProcessor;
use Monolog\LogRecord;

/**
 * Removes webhook secrets from every log record of every channel (no
 * channel on the attribute: MonologBundle adds it to all channel loggers,
 * including `request`, whose RouterListener logs `request_uri` and
 * `route_parameters` of each matched route).
 *
 * Redacted in the message, the context and the extra fields, recursively:
 *  - the secret path segment: everything after `/webhook/<slug>/` up to
 *    whitespace, a quote, `?` or `#` becomes `********`;
 *  - `route_parameters.secret`;
 *  - the values of the secret headers `X-Webhook-Token`, `X-Gitlab-Token`
 *    and `webhook-signature`, as array keys in any spelling (`x_gitlab_token`,
 *    `HTTP_X_GITLAB_TOKEN`) and as `Name: value` in a string;
 *  - the messages of exceptions in the context (and their previous chain),
 *    e.g. the "No route found for "GET http://…/webhook/<slug>/<secret>""
 *    of a 405.
 *
 * Needs monolog/monolog 3 (only active where MonologBundle registers it).
 */
#[AsMonologProcessor]
final class WebhookSecretRedactionProcessor
{
    public const string MASK = '********';

    /** Header names whose values are secret (lower case, `-` separated). */
    public const array SECRET_HEADERS = ['x-webhook-token', 'x-gitlab-token', 'webhook-signature'];

    private const string PATH_PATTERN = '~(/webhook/[^/\s?#"\'<>]+/)[^\s?#"\'<>]+~';
    private const string HEADER_PATTERN = '~\b(X[-_]Webhook[-_]Token|X[-_]Gitlab[-_]Token|Webhook[-_]Signature)(["\']?\s*[:=]>?\s*["\']?)[^"\'\r\n]+~i';
    private const int MAX_DEPTH = 10;

    public function __invoke(LogRecord $record): LogRecord
    {
        $message = self::redactString($record->message);
        $context = self::redactArray($record->context, null, 0);
        $extra = self::redactArray($record->extra, null, 0);

        if ($message === $record->message && $context === $record->context && $extra === $record->extra) {
            return $record;
        }

        return $record->with(message: $message, context: $context, extra: $extra);
    }

    public static function redactString(string $value): string
    {
        if (false === stripos($value, '/webhook/') && false === stripos($value, 'token') && false === stripos($value, 'signature')) {
            return $value;
        }

        $value = preg_replace(self::PATH_PATTERN, '${1}'.self::MASK, $value) ?? self::MASK;

        return preg_replace(self::HEADER_PATTERN, '${1}${2}'.self::MASK, $value) ?? self::MASK;
    }

    public static function isSecretHeader(string $name): bool
    {
        $name = str_replace('_', '-', strtolower($name));
        if (str_starts_with($name, 'http-')) {
            $name = substr($name, 5);
        }

        return \in_array($name, self::SECRET_HEADERS, true);
    }

    /**
     * @param array<mixed> $values
     *
     * @return array<mixed>
     */
    private static function redactArray(array $values, int|string|null $parentKey, int $depth): array
    {
        foreach ($values as $key => $value) {
            $values[$key] = self::redactValue($value, $key, $parentKey, $depth + 1);
        }

        return $values;
    }

    private static function redactValue(mixed $value, int|string $key, int|string|null $parentKey, int $depth): mixed
    {
        if (\is_string($key) && self::isSecretHeader($key) && null !== $value && [] !== $value) {
            return self::MASK;
        }
        if ('secret' === $key && 'route_parameters' === $parentKey && null !== $value) {
            return self::MASK;
        }
        if (\is_string($value)) {
            return self::redactString($value);
        }
        if (\is_array($value)) {
            return $depth > self::MAX_DEPTH ? $value : self::redactArray($value, $key, $depth);
        }
        if ($value instanceof \Throwable) {
            self::redactThrowable($value);
        }

        return $value;
    }

    /**
     * Rewrites the message of the exception and its previous ones in place,
     * so that every formatter (line, JSON, the error page in debug mode)
     * sees the redacted text.
     */
    private static function redactThrowable(\Throwable $throwable): void
    {
        for ($depth = 0; null !== $throwable && $depth < self::MAX_DEPTH; ++$depth) {
            $redacted = self::redactString($throwable->getMessage());
            if ($redacted !== $throwable->getMessage()) {
                $property = new \ReflectionProperty($throwable instanceof \Exception ? \Exception::class : \Error::class, 'message');
                $property->setValue($throwable, $redacted);
            }
            $throwable = $throwable->getPrevious();
        }
    }
}
