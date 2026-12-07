<?php

// file generated with AI assistance: Claude Code - 2026-12-07 11:56:08 UTC

declare(strict_types=1);

namespace Dmstr\Webhook\Answer\Reply\Gitlab;

use Dmstr\Webhook\Adapter\GitlabParser;
use Dmstr\Webhook\Answer\Reply\AnswerReplyPortInterface;
use Dmstr\Webhook\Answer\Reply\AnswerReplyResult;
use Dmstr\Webhook\Entity\WebhookEvent;
use Dmstr\Webhook\Model\Reference;
use Dmstr\Webhook\Reply\Gitlab\Exception\DiscussionNotFoundException;
use Dmstr\Webhook\Reply\Gitlab\Exception\DiscussionNotRepliableException;
use Dmstr\Webhook\Reply\Gitlab\Exception\ReplyConnectionException;
use Dmstr\Webhook\Reply\Gitlab\GitlabNote;
use Dmstr\Webhook\Reply\Gitlab\GitlabNoteable;
use Dmstr\Webhook\Reply\Gitlab\GitlabReplyClient;
use Psr\Log\LoggerInterface;

/**
 * Posts answers to GitLab through {@see GitlabReplyClient}, with the reply
 * connection of the event's endpoint, and nothing else: only
 * {@see GitlabReplyClient::replyToDiscussion()} and
 * {@see GitlabReplyClient::addNote()}, no other operation, no HTTP of its own.
 *
 * An event is a GitLab event when its endpoint's adapter is
 * {@see GitlabParser::SOURCE} (the event's own `source` is the endpoint path
 * `/webhook/<slug>`). The stored references, as {@see GitlabParser} writes
 * them: project kind {@see Reference::PROJECT} with the project id, target
 * kind {@see Reference::MERGE_REQUEST} or {@see Reference::ISSUE} with the
 * project-scoped `iid`, discussion kind {@see Reference::DISCUSSION} with the
 * discussion id. Another target kind, a missing project, a missing or
 * non-numeric target id, or an event of another source →
 * {@see AnswerReplyResult::targetUnsupported()}, without a request.
 *
 * With a discussion: one reply in it. When GitLab reports the discussion as
 * not found (404) or not repliable (400), or without a discussion: one new
 * note on the target, `<quote>\n\n<body>` (only `<body>` without a quote or
 * with an empty one). The fallback is tried once. A missing or unusable reply
 * connection → {@see AnswerReplyResult::connectionUnusable()} (no request);
 * every other failure → {@see AnswerReplyResult::failed()}.
 *
 * The reference of a posted note is its GitLab note id as a decimal string
 * (e.g. `"1234"`): the form of the `noteId` of an event (kind
 * {@see Reference::NOTE}, `object_attributes.id`), so a later event about
 * that note carries the same id.
 *
 * Never throws. Log records on the channel `webhook` name the event id, the
 * outcome and the exception class, never a message, the body or the quote.
 */
final readonly class GitlabAnswerReplyPort implements AnswerReplyPortInterface
{
    private const array NOTEABLES = [
        Reference::MERGE_REQUEST => GitlabNoteable::MergeRequest,
        Reference::ISSUE => GitlabNoteable::Issue,
    ];

    public function __construct(
        private GitlabReplyClient $client,
        private ?LoggerInterface $webhookLogger = null,
    ) {
    }

    public function supports(WebhookEvent $event): bool
    {
        return GitlabParser::SOURCE === $event->getEndpoint()->getSourceType();
    }

    public function post(WebhookEvent $event, string $body, ?string $quote = null): AnswerReplyResult
    {
        try {
            return $this->send($event, $body, $quote);
        } catch (ReplyConnectionException $e) {
            return $this->log($event, AnswerReplyResult::connectionUnusable(), $e);
        } catch (\Throwable $e) {
            return $this->log($event, AnswerReplyResult::failed(), $e);
        }
    }

    private function send(WebhookEvent $event, string $body, ?string $quote): AnswerReplyResult
    {
        $noteable = self::NOTEABLES[$event->getTargetKind() ?? ''] ?? null;
        $projectId = Reference::PROJECT === $event->getProjectKind() ? $event->getProjectId() : null;
        $iid = $event->getTargetId();
        if (!$this->supports($event) || null === $noteable || null === $projectId || '' === trim($projectId)
            || null === $iid || 1 !== preg_match('/^[1-9][0-9]*\z/', $iid)) {
            return $this->log($event, AnswerReplyResult::targetUnsupported());
        }

        $endpoint = $event->getEndpoint();
        $discussionId = Reference::DISCUSSION === $event->getDiscussionKind() ? $event->getDiscussionId() : null;
        if (null !== $discussionId && '' !== trim($discussionId)) {
            try {
                return $this->log($event, self::posted($this->client->replyToDiscussion($endpoint, $noteable, $projectId, (int) $iid, $discussionId, $body)));
            } catch (DiscussionNotFoundException|DiscussionNotRepliableException $e) {
                $this->webhookLogger?->info('Answer reply: discussion of event {event} not repliable ({exception}), posting a new note.', ['event' => $event->getId()->toRfc4122(), 'exception' => $e::class]);
            }
        }

        $note = null === $quote || '' === $quote ? $body : $quote."\n\n".$body;

        return $this->log($event, self::posted($this->client->addNote($endpoint, $noteable, $projectId, (int) $iid, $note)));
    }

    private static function posted(GitlabNote $note): AnswerReplyResult
    {
        return AnswerReplyResult::posted((string) $note->id);
    }

    private function log(WebhookEvent $event, AnswerReplyResult $result, ?\Throwable $e = null): AnswerReplyResult
    {
        $context = ['event' => $event->getId()->toRfc4122(), 'outcome' => $result->outcome->value];
        if (null === $e) {
            $this->webhookLogger?->info('Answer reply: event {event} ended with {outcome}.', $context);
        } else {
            $this->webhookLogger?->warning('Answer reply: event {event} ended with {outcome} ({exception}).', $context + ['exception' => $e::class]);
        }

        return $result;
    }
}
