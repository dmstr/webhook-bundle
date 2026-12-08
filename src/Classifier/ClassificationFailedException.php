<?php

// file generated with AI assistance: Claude Code - 2026-12-08 10:00:35 UTC

declare(strict_types=1);

namespace Dmstr\Webhook\Classifier;

/**
 * The one failure of a classification attempt ({@see EventClassifier::classify()})
 * that is worth a retry: it carries only a category ({@see self::$category})
 * and its message is built from it alone: `Classification failed: <category>.`
 *
 *  - {@see self::AGENT_FAILED}: the classifier agent reported a transient
 *    failure, or threw although its port must not;
 *  - {@see self::CLASSIFICATION_FAILED}: anything else that failed during
 *    the attempt (e.g. the database).
 *
 * Never with a previous exception and never with the text of the original
 * failure: Messenger keeps the message of a failed handler in its log
 * records and, as `ErrorDetailsStamp`, in the retried envelope and the
 * failure transport; the text of a provider, a transport or the database
 * may carry a host, a secret or parts of the note. Retried by the
 * transport's retry strategy; after the last attempt
 * {@see ClassificationFailureListener} ends the event as `ignored`
 * (`classifier_failed`).
 */
final class ClassificationFailedException extends \RuntimeException
{
    public const string MESSAGE = 'Classification failed: %s.';

    public const string AGENT_FAILED = 'agent_failed';
    public const string CLASSIFICATION_FAILED = 'classification_failed';

    public function __construct(public readonly string $category)
    {
        parent::__construct(\sprintf(self::MESSAGE, $category));
    }
}
