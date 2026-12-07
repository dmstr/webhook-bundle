<?php

// file generated with AI assistance: Claude Code - 2026-12-03 21:52:40 UTC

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
use Symfony\Component\Webhook\Exception\RejectWebhookException;

/**
 * Source `gitlab` (disabled by default): project or group webhooks of
 * GitLab, built and tested against the payloads of GitLab 15.11.
 *
 * Verification: the header `X-Gitlab-Token` equals the endpoint secret
 * (`hash_equals()`); a missing or empty token fails.
 *
 * Hook kinds, by the header `X-Gitlab-Event` (the payload's `object_kind`
 * must agree, else the delivery is accepted without an event):
 *  - `Note Hook` and `Confidential Note Hook` on a merge request or an
 *    issue → type {@see self::TYPE_NOTE}; a note on a commit or a snippet
 *    is accepted without an event;
 *  - `Merge Request Hook` → {@see self::TYPE_MERGE_REQUEST};
 *  - `Tag Push Hook` → {@see self::TYPE_TAG_PUSH};
 *  - every other hook kind (`Push Hook`, `Issue Hook`, `Pipeline Hook`, …)
 *    is accepted without an event.
 *
 * Event context (no text of the source: note bodies, titles, descriptions
 * and commit messages stay in the stored payload):
 *  - actor: `user.id` (tag push: `user_id`) as string, display name
 *    `user.name` (`user_name`); never the username;
 *  - references: project (`project_id`), target `merge_request` or `issue`
 *    with the project-scoped `iid` (tag push: kind `tag` with the tag
 *    name), note (`object_attributes.id`) and discussion
 *    (`object_attributes.discussion_id`) for notes;
 *  - facts of a note: system generated from `object_attributes.system`;
 *    edit Yes when `object_attributes.updated_at` differs from
 *    `created_at`, No when they are equal; confidential Yes when the
 *    payload's `event_type` is `confidential_note` (internal notes and
 *    notes on confidential issues; header `Confidential Note Hook`) or
 *    `issue.confidential` is true, else No; mentions the endpoint per
 *    {@see MarkdownMention} on `object_attributes.note`, unknown without an
 *    endpoint handle. A merge request or tag push hook mentions nobody
 *    (No) and is not confidential (No); system generated and edit are
 *    unknown;
 *  - filter attributes: see {@see self::ATTRIBUTES}, each only where the
 *    payload has it.
 *
 * Dedupe key: the semantic key alone. GitLab 15.11 sends a delivery UUID
 * (`X-Gitlab-Event-UUID`), but a resend of a delivery carries the identical
 * body with a new UUID, so the UUID cannot be part of the key. Per kind:
 *  - note: `gitlab:note:<project id>:<note id>:<updated_at>`;
 *  - merge request: `gitlab:merge_request:<project id>:<iid>:<action>:<updated_at>`;
 *  - tag push: `gitlab:tag_push:<project id>:<ref>:<before>:<after>`;
 *  - when a part is missing: `gitlab:<kind>:sha256:<hash of the raw body>`.
 *
 * Event time: `object_attributes.updated_at` of a note or merge request;
 * none for a tag push.
 *
 * Text of the triggering note ({@see TriggeringNoteTextInterface}): the
 * raw `object_attributes.note` of a stored payload with `object_kind`
 * `note`, unmodified.
 */
#[AsWebhookAdapter(self::SOURCE)]
final class GitlabParser extends AbstractWebhookParser implements TriggeringNoteTextInterface
{
    public const string SOURCE = 'gitlab';
    public const string TOKEN_HEADER = 'X-Gitlab-Token';
    public const string EVENT_HEADER = 'X-Gitlab-Event';

    public const string HOOK_NOTE = 'Note Hook';
    public const string HOOK_CONFIDENTIAL_NOTE = 'Confidential Note Hook';
    public const string HOOK_MERGE_REQUEST = 'Merge Request Hook';
    public const string HOOK_TAG_PUSH = 'Tag Push Hook';

    public const string TYPE_NOTE = 'gitlab.note';
    public const string TYPE_MERGE_REQUEST = 'gitlab.merge_request';
    public const string TYPE_TAG_PUSH = 'gitlab.tag_push';

    /** Reference kind of a tag (tag push), next to the shared kinds of {@see Reference}. */
    public const string TAG = 'tag';

    /**
     * The declared filter attributes:
     *  - `project_id`: the project id (every kind);
     *  - `project_path`: the project's `path_with_namespace` (every kind);
     *  - `noteable_type`: `MergeRequest` or `Issue` (notes);
     *  - `target_iid`: the `iid` of the merge request or issue (notes,
     *    merge requests);
     *  - `action`: the merge request action, e.g. `open`, `update`,
     *    `approved`, `merge` (merge requests).
     */
    public const array ATTRIBUTES = [
        'action' => AttributeKind::String,
        'noteable_type' => AttributeKind::String,
        'project_id' => AttributeKind::Integer,
        'project_path' => AttributeKind::String,
        'target_iid' => AttributeKind::Integer,
    ];

    private const array NOTEABLE_TARGETS = ['MergeRequest' => Reference::MERGE_REQUEST, 'Issue' => Reference::ISSUE];
    private const string TIME_PATTERN = '/^\d{4}-\d{2}-\d{2}[ T]\d{2}:\d{2}:\d{2}(\.\d{1,9})?( ?UTC|Z|[+-]\d{2}:?\d{2})\z/';
    private const string TAG_PREFIX = 'refs/tags/';

    public function verificationStrategy(): VerificationStrategy
    {
        return VerificationStrategy::HeaderToken;
    }

    public function filterAttributes(): FilterAttributes
    {
        return new FilterAttributes(self::ATTRIBUTES);
    }

    protected function doParse(Request $request, #[\SensitiveParameter] string $secret): ?RemoteEvent
    {
        $token = $request->headers->get(self::TOKEN_HEADER);
        if (null === $token || '' === $token || '' === $secret || !hash_equals($secret, $token)) {
            throw new RejectWebhookException(401, 'Invalid token.');
        }

        $payload = self::jsonPayload($request);

        return match ([$request->headers->get(self::EVENT_HEADER), $payload['object_kind'] ?? null]) {
            [self::HOOK_NOTE, 'note'], [self::HOOK_CONFIDENTIAL_NOTE, 'note'] => self::note($request, $payload),
            [self::HOOK_MERGE_REQUEST, 'merge_request'] => self::mergeRequest($request, $payload),
            [self::HOOK_TAG_PUSH, 'tag_push'] => self::tagPush($request, $payload),
            default => null,
        };
    }

    public function triggeringNoteText(string $payload): ?string
    {
        try {
            $decoded = json_decode($payload, true, 512, \JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return null;
        }
        if (!\is_array($decoded) || 'note' !== ($decoded['object_kind'] ?? null)) {
            return null;
        }

        $text = self::map($decoded, 'object_attributes')['note'] ?? null;

        // Whitespace-only counts as no text, Unicode spaces included (JSON is valid UTF-8).
        return \is_string($text) && 1 === preg_match('/[^\s\p{Z}\x{200B}\x{FEFF}]/u', $text) ? $text : null;
    }

    /**
     * @param array<mixed> $payload
     */
    private static function note(Request $request, array $payload): ?WebhookRemoteEvent
    {
        $note = self::map($payload, 'object_attributes');
        $noteableType = $note['noteable_type'] ?? null;
        if (!\is_string($noteableType) || !isset(self::NOTEABLE_TARGETS[$noteableType])) {
            return null;
        }

        $projectId = self::projectId($payload);
        $noteId = self::int($note, 'id');
        $updatedAt = self::string($note, 'updated_at');
        $createdAt = self::string($note, 'created_at');
        // The noteable object travels next to the note: `merge_request` or `issue`.
        $targetKind = self::NOTEABLE_TARGETS[$noteableType];
        $targetIid = self::int(self::map($payload, $targetKind), 'iid');
        $discussionId = self::string($note, 'discussion_id');
        $text = $note['note'] ?? null;
        $handle = self::endpointHandle($request);
        $confidential = 'confidential_note' === ($payload['event_type'] ?? null)
            || self::HOOK_CONFIDENTIAL_NOTE === $request->headers->get(self::EVENT_HEADER)
            || true === (self::map($payload, 'issue')['confidential'] ?? null);

        $context = new EventContext(
            actor: self::actor(self::int(self::map($payload, 'user'), 'id'), self::string(self::map($payload, 'user'), 'name')),
            project: self::reference(Reference::PROJECT, $projectId),
            target: self::reference($targetKind, $targetIid),
            note: self::reference(Reference::NOTE, $noteId),
            discussion: self::reference(Reference::DISCUSSION, $discussionId),
            facts: new EventFacts(
                systemGenerated: Fact::fromBool(\is_bool($note['system'] ?? null) ? $note['system'] : null),
                edit: null === $createdAt || null === $updatedAt ? Fact::Unknown : Fact::fromBool($createdAt !== $updatedAt),
                confidential: Fact::fromBool($confidential),
                mentionsEndpoint: null === $handle || !\is_string($text) ? Fact::Unknown : Fact::fromBool(MarkdownMention::mentions($text, $handle)),
            ),
            attributes: self::attributes($payload, $projectId, [
                'noteable_type' => $noteableType,
                'target_iid' => $targetIid,
            ]),
        );

        return new WebhookRemoteEvent(
            self::TYPE_NOTE,
            self::dedupeKey($request, 'note', [$projectId, $noteId, $updatedAt]),
            $payload,
            self::time($updatedAt),
            $context,
        );
    }

    /**
     * @param array<mixed> $payload
     */
    private static function mergeRequest(Request $request, array $payload): WebhookRemoteEvent
    {
        $attributes = self::map($payload, 'object_attributes');
        $projectId = self::projectId($payload);
        $iid = self::int($attributes, 'iid');
        $action = self::string($attributes, 'action');
        $updatedAt = self::string($attributes, 'updated_at');

        $context = new EventContext(
            actor: self::actor(self::int(self::map($payload, 'user'), 'id'), self::string(self::map($payload, 'user'), 'name')),
            project: self::reference(Reference::PROJECT, $projectId),
            target: self::reference(Reference::MERGE_REQUEST, $iid),
            facts: new EventFacts(confidential: Fact::No, mentionsEndpoint: Fact::No),
            attributes: self::attributes($payload, $projectId, [
                'target_iid' => $iid,
                'action' => $action,
            ]),
        );

        return new WebhookRemoteEvent(
            self::TYPE_MERGE_REQUEST,
            self::dedupeKey($request, 'merge_request', [$projectId, $iid, $action, $updatedAt]),
            $payload,
            self::time($updatedAt),
            $context,
        );
    }

    /**
     * @param array<mixed> $payload
     */
    private static function tagPush(Request $request, array $payload): WebhookRemoteEvent
    {
        $projectId = self::projectId($payload);
        $ref = self::string($payload, 'ref');
        $tag = null !== $ref && str_starts_with($ref, self::TAG_PREFIX) ? substr($ref, \strlen(self::TAG_PREFIX)) : $ref;

        $context = new EventContext(
            actor: self::actor(self::int($payload, 'user_id'), self::string($payload, 'user_name')),
            project: self::reference(Reference::PROJECT, $projectId),
            target: self::reference(self::TAG, '' === $tag ? null : $tag),
            facts: new EventFacts(confidential: Fact::No, mentionsEndpoint: Fact::No),
            attributes: self::attributes($payload, $projectId, []),
        );

        return new WebhookRemoteEvent(
            self::TYPE_TAG_PUSH,
            self::dedupeKey($request, 'tag_push', [$projectId, $ref, self::string($payload, 'before'), self::string($payload, 'after')]),
            $payload,
            null,
            $context,
        );
    }

    /**
     * The readable semantic key, or the body hash when a part is missing.
     *
     * @param list<int|string|null> $parts
     */
    private static function dedupeKey(Request $request, string $kind, array $parts): string
    {
        if (\in_array(null, $parts, true)) {
            return 'gitlab:'.$kind.':sha256:'.self::bodyHash($request);
        }

        return 'gitlab:'.$kind.':'.implode(':', $parts);
    }

    /**
     * The declared attributes that apply: project id and path, plus the
     * given ones that have a value.
     *
     * @param array<mixed>                 $payload
     * @param array<string, int|string|null> $more
     *
     * @return array<string, int|string>
     */
    private static function attributes(array $payload, ?int $projectId, array $more): array
    {
        $attributes = [
            'project_id' => $projectId,
            'project_path' => self::string(self::map($payload, 'project'), 'path_with_namespace'),
        ] + $more;

        return array_filter($attributes, static fn (int|string|null $value): bool => null !== $value);
    }

    /**
     * @param array<mixed> $payload
     */
    private static function projectId(array $payload): ?int
    {
        return self::int($payload, 'project_id') ?? self::int(self::map($payload, 'project'), 'id');
    }

    private static function actor(?int $id, ?string $name): ?Actor
    {
        return null === $id ? null : new Actor((string) $id, $name);
    }

    private static function reference(string $kind, int|string|null $id): ?Reference
    {
        return null === $id || '' === trim((string) $id) ? null : new Reference($kind, (string) $id);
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
     * @param array<mixed> $data
     */
    private static function int(array $data, string $key): ?int
    {
        return \is_int($data[$key] ?? null) ? $data[$key] : null;
    }

    /**
     * A non-empty string, clipped so that a key part stays within the
     * column even before the intake hashes an overlong key.
     *
     * @param array<mixed> $data
     */
    private static function string(array $data, string $key): ?string
    {
        $value = $data[$key] ?? null;

        return \is_string($value) && '' !== $value ? mb_substr($value, 0, WebhookEvent::MAX_DEDUPE_KEY_LENGTH) : null;
    }
}

// - revised 2026-12-07 (capability TriggeringNoteTextInterface)
