<?php

// file generated with AI assistance: Claude Code - 2026-12-03 22:59:36 UTC

declare(strict_types=1);

namespace Dmstr\Webhook\Adapter;

use Dmstr\Webhook\Entity\WebhookEvent;
use Dmstr\Webhook\Model\Actor;
use Dmstr\Webhook\Model\AttributeKind;
use Dmstr\Webhook\Model\EventContext;
use Dmstr\Webhook\Model\EventFacts;
use Dmstr\Webhook\Model\Fact;
use Dmstr\Webhook\Model\FilterAttributes;
use Dmstr\Webhook\Model\Reference;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\RemoteEvent\RemoteEvent;

/**
 * Source `basecamp4` (disabled by default): project webhooks of Basecamp 4
 * (the API of Basecamp 3, `bc3-api`, section "Webhooks"), built against the
 * documented payload: `id`, `kind`, `details`, `created_at`, `recording`
 * (with `type`, `bucket` and `creator`) and the top-level `creator`.
 *
 * Verification: Basecamp signs nothing and sends no secret header, so the
 * hook URL carries the secret, `https://<host>/webhook/<slug>/<secret>`
 * ({@see VerificationStrategy::PathSecret}, checked by
 * {@see AbstractWebhookParser::verifyPathSecret()}). A secret in a header
 * instead of the path fails.
 *
 * Every verified delivery is an event, whatever its kind: type
 * `basecamp4.<kind>` with the payload's `kind` verbatim when it matches
 * {@see self::KIND_PATTERN} (e.g. `basecamp4.comment_created`,
 * `basecamp4.kanban_card_moved`), else {@see self::TYPE_UNKNOWN}. A body
 * that is not JSON gives an event of that type with an empty payload, as
 * the helpers of {@see AbstractWebhookParser} decode it.
 *
 * Event context (no text of the source: titles, content, `details` and
 * every name but the actor's display name stay in the stored payload):
 *  - actor: `creator.id` (int or a string of digits) as string, display
 *    name `creator.name`; never a name or an e-mail address as id. The
 *    agent of a delegated action (`performed_by`) is not the actor:
 *    Basecamp attributes the action to `creator`;
 *  - references: project (`recording.bucket.id`) and target, kind
 *    {@see self::RECORDING}, with `recording.id`; no note or discussion;
 *  - facts: edit per {@see self::editFact()}; system generated,
 *    confidential and mentions the endpoint are unknown (Basecamp has no
 *    equivalent in the payload);
 *  - filter attributes: see {@see self::ATTRIBUTES}, each only where the
 *    payload has it.
 *
 * Edit rule: Basecamp documents the lifecycle events of every type as
 * `<type>_created / <type>_active`, `<type>_title_updated /
 * <type>_content_updated`, `<type>_copied / <type>_inserted`,
 * `<type>_archived / <type>_unarchived`, `<type>_trashed /
 * <type>_untrashed` and `<type>_deleted`. Only the two `…_updated` kinds
 * change the content of an existing object: edit Yes for a kind ending in
 * one of {@see self::EDIT_SUFFIXES}; No for a kind ending in
 * {@see self::CREATE_SUFFIX} (the object is new, e.g. `comment_created`);
 * Unknown for every other kind (archived, trashed, completed, moved,
 * copied, assignment or subscribers changed, …) and without a valid kind.
 *
 * Dedupe key: `basecamp4:event:<id>` from the top-level event `id` (an int
 * or a string of digits) when the payload also has a valid `kind`, else
 * `basecamp4:event:sha256:<hash of the raw body>`. Headers (e.g.
 * `X-Request-Id`) never enter the key.
 *
 * Event time: the top-level `created_at` when it parses as a timestamp.
 */
#[AsWebhookAdapter(self::SOURCE)]
final class Basecamp4Parser extends AbstractWebhookParser
{
    public const string SOURCE = 'basecamp4';

    /** Type of a delivery without a valid `kind`. */
    public const string TYPE_UNKNOWN = 'basecamp4.unknown';

    /** Prefix of the type: `basecamp4.<kind>`. */
    public const string TYPE_PREFIX = 'basecamp4.';

    /** Reference kind of the recording the event is about, next to the shared kinds of {@see Reference}. */
    public const string RECORDING = 'recording';

    /** A `kind` taken into the type and the dedupe key. */
    public const string KIND_PATTERN = '/^[a-z0-9_]{1,100}\z/';

    /**
     * The declared filter attributes:
     *  - `kind`: the event kind, e.g. `comment_created`, `todo_completed`
     *    (only a kind that matches {@see self::KIND_PATTERN});
     *  - `project_id`: the project (`recording.bucket.id`);
     *  - `recording_type`: the type of the recording, e.g. `Message`,
     *    `Comment`, `Todo`, `Kanban::Card`.
     */
    public const array ATTRIBUTES = [
        'kind' => AttributeKind::String,
        'project_id' => AttributeKind::Integer,
        'recording_type' => AttributeKind::String,
    ];

    /** Kinds that change the content of an existing object (edit Yes). */
    public const array EDIT_SUFFIXES = ['_title_updated', '_content_updated'];

    /** Kinds that create an object (edit No). */
    public const string CREATE_SUFFIX = '_created';

    private const string KEY_PREFIX = 'basecamp4:event:';
    private const string ID_PATTERN = '/^[0-9]{1,20}\z/';
    private const string TIME_PATTERN = '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(\.\d{1,9})?(Z|[+-]\d{2}:?\d{2})\z/';

    public function verificationStrategy(): VerificationStrategy
    {
        return VerificationStrategy::PathSecret;
    }

    public function filterAttributes(): FilterAttributes
    {
        return new FilterAttributes(self::ATTRIBUTES);
    }

    protected function doParse(Request $request, #[\SensitiveParameter] string $secret): RemoteEvent
    {
        self::verifyPathSecret($request, $secret);

        $payload = self::jsonPayload($request);
        $kind = $payload['kind'] ?? null;
        $kind = \is_string($kind) && 1 === preg_match(self::KIND_PATTERN, $kind) ? $kind : null;
        $eventId = self::id($payload, 'id');

        $recording = self::map($payload, 'recording');
        $projectId = self::id(self::map($recording, 'bucket'), 'id');
        $creator = self::map($payload, 'creator');
        $creatorId = self::id($creator, 'id');

        $context = new EventContext(
            actor: null === $creatorId ? null : new Actor($creatorId, self::string($creator, 'name')),
            project: self::reference(Reference::PROJECT, $projectId),
            target: self::reference(self::RECORDING, self::id($recording, 'id')),
            facts: new EventFacts(edit: self::editFact($kind)),
            attributes: array_filter([
                'kind' => $kind,
                'project_id' => self::integer($projectId),
                'recording_type' => self::string($recording, 'type'),
            ], static fn (int|string|null $value): bool => null !== $value),
        );

        return new WebhookRemoteEvent(
            null === $kind ? self::TYPE_UNKNOWN : self::TYPE_PREFIX.$kind,
            null === $kind || null === $eventId ? self::KEY_PREFIX.'sha256:'.self::bodyHash($request) : self::KEY_PREFIX.$eventId,
            $payload,
            self::time(self::string($payload, 'created_at')),
            $context,
        );
    }

    /**
     * The edit fact of a kind: Yes for `…_title_updated` and
     * `…_content_updated`, No for `…_created`, else Unknown.
     */
    private static function editFact(?string $kind): Fact
    {
        if (null === $kind) {
            return Fact::Unknown;
        }
        foreach (self::EDIT_SUFFIXES as $suffix) {
            if (str_ends_with($kind, $suffix)) {
                return Fact::Yes;
            }
        }

        return str_ends_with($kind, self::CREATE_SUFFIX) ? Fact::No : Fact::Unknown;
    }

    private static function reference(string $kind, ?string $id): ?Reference
    {
        return null === $id ? null : new Reference($kind, $id);
    }

    /**
     * A Basecamp id as a string of digits: a non-negative int, or a string
     * of digits taken verbatim; null for anything else.
     *
     * @param array<mixed> $data
     */
    private static function id(array $data, string $key): ?string
    {
        $value = $data[$key] ?? null;
        if (\is_int($value)) {
            return $value >= 0 ? (string) $value : null;
        }

        return \is_string($value) && 1 === preg_match(self::ID_PATTERN, $value) ? $value : null;
    }

    /** The id as int, when it is one in canonical form (no leading zeros, in range). */
    private static function integer(?string $id): ?int
    {
        return null !== $id && (string) (int) $id === $id ? (int) $id : null;
    }

    private static function time(?string $value): ?\DateTimeImmutable
    {
        if (null === $value || 1 !== preg_match(self::TIME_PATTERN, $value)) {
            return null;
        }

        try {
            return new \DateTimeImmutable($value);
        } catch (\Exception) {
            return null;
        }
    }

    /**
     * @param array<mixed> $data
     *
     * @return array<mixed>
     */
    private static function map(array $data, string $key): array
    {
        return \is_array($data[$key] ?? null) ? $data[$key] : [];
    }

    /**
     * A non-empty string, clipped to the length of a stored key.
     *
     * @param array<mixed> $data
     */
    private static function string(array $data, string $key): ?string
    {
        $value = $data[$key] ?? null;

        return \is_string($value) && '' !== $value ? mb_substr($value, 0, WebhookEvent::MAX_DEDUPE_KEY_LENGTH) : null;
    }
}
