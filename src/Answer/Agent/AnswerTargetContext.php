<?php

// file generated with AI assistance: Claude Code - 2026-12-10 23:54:34 UTC

declare(strict_types=1);

namespace Dmstr\Webhook\Answer\Agent;

use Dmstr\Webhook\Model\Reference;

/**
 * The target of a question: the numeric project id, the kind of the object
 * the question is about (`merge_request` or `issue`) and its number inside
 * the project (the `iid` of GitLab, not a global id), as the answer worker
 * reads them from the reference columns of the event, never from its
 * payload ({@see AnswerAgentRequest::$targetContext}).
 *
 * Always all three identifiers or none: an instance holds only values that
 * pass {@see self::rejection()}, so an implementation of
 * {@see AnswerAgentInterface} may insert them into a text verbatim. They
 * are identifiers, never text of the source object.
 */
final readonly class AnswerTargetContext
{
    /** The target kinds a context is built for. */
    public const array TARGET_KINDS = [Reference::MERGE_REQUEST, Reference::ISSUE];

    /** Digits of an id at most: a positive signed 64-bit integer has up to 19. */
    public const int MAX_ID_DIGITS = 19;

    /** A positive decimal integer without sign, leading zero, whitespace or line break, at most {@see self::MAX_ID_DIGITS} digits. */
    public const string ID_PATTERN = '/^[1-9][0-9]{0,18}\z/';

    /** Cases of {@see self::rejection()}: names of the failed check, never a value. */
    public const string PROJECT_KIND_UNSUPPORTED = 'project_kind_unsupported';
    public const string TARGET_KIND_UNSUPPORTED = 'target_kind_unsupported';
    public const string PROJECT_ID_INVALID = 'project_id_invalid';
    public const string TARGET_ID_INVALID = 'target_id_invalid';

    /**
     * @param string $projectId  the numeric project id
     * @param string $targetKind {@see Reference::MERGE_REQUEST} or {@see Reference::ISSUE}
     * @param string $targetId   the number of the target inside its project
     *
     * @throws \InvalidArgumentException when a value fails its check (the message names the check, never the value)
     */
    public function __construct(
        public string $projectId,
        public string $targetKind,
        public string $targetId,
    ) {
        $rejection = self::rejection(Reference::PROJECT, $projectId, $targetKind, $targetId);
        if (null !== $rejection) {
            throw new \InvalidArgumentException(\sprintf('An answer target context needs valid identifiers (%s).', $rejection));
        }
    }

    /**
     * The first check the reference columns of an event fail, one of the
     * case constants, or null when a context can be built from them.
     */
    public static function rejection(?string $projectKind, ?string $projectId, ?string $targetKind, ?string $targetId): ?string
    {
        return match (true) {
            Reference::PROJECT !== $projectKind => self::PROJECT_KIND_UNSUPPORTED,
            !\in_array($targetKind, self::TARGET_KINDS, true) => self::TARGET_KIND_UNSUPPORTED,
            !self::isId($projectId) => self::PROJECT_ID_INVALID,
            !self::isId($targetId) => self::TARGET_ID_INVALID,
            default => null,
        };
    }

    private static function isId(?string $value): bool
    {
        return null !== $value && 1 === preg_match(self::ID_PATTERN, $value);
    }
}
