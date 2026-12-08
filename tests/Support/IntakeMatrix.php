<?php

// file generated with AI assistance: Claude Code - 2026-12-03 20:20:45 UTC

declare(strict_types=1);

namespace Dmstr\Webhook\Tests\Support;

use Dmstr\Webhook\Model\IgnoreReason;
use Dmstr\Webhook\Tests\Kernel\ActorlessTestAdapter;
use Dmstr\Webhook\Tests\Kernel\ContextTestAdapter;

/**
 * The source-neutral rows of the intake matrix: every single-request case
 * of filters, allowlist and routing that needs no real source, in both
 * modes, driven through {@see ContextTestAdapter} (context from the body),
 * {@see ActorlessTestAdapter} (a source without actor and facts) and the
 * plain `passthrough` adapter. Cases that need several requests (rate limit
 * per actor, duplicates, handler transitions) are test methods of their
 * own. A source with fixtures (e.g. GitLab) adds its rows in its own
 * provider with the same {@see IntakeCase} shape.
 */
final class IntakeMatrix
{
    /** The endpoint's own identity in the source. */
    public const string BOT_ID = '1000';
    public const string BOT_HANDLE = 'matrix-bot';
    /** On the allowlist. */
    public const array ANN = ['id' => '42', 'name' => 'Ann'];
    /** Not on the allowlist. */
    public const array STRANGER = ['id' => '77', 'name' => 'Mallory'];

    /** The classifier agent of the classifier rows (an opaque id to the intake). */
    public const string CLASSIFIER_AGENT = 'matrix-classifier';

    /** The filter attributes of the classifier rows (declared by the context adapter). */
    public const array CLASSIFIER_ATTRIBUTES = ['noteable_type' => 'Issue', 'project_id' => 7, 'confidential' => false];

    /** The facts of a note that mentions the endpoint and passes every filter. */
    public const array CLEAN = ['systemGenerated' => false, 'edit' => false, 'confidential' => false, 'mentionsEndpoint' => true];

    /**
     * An endpoint with own identity, an allowlist of 42 and 43 and one
     * catch-all route `all`; $overrides replace single keys.
     *
     * @param array<string, mixed> $overrides
     *
     * @return array<string, mixed>
     */
    public static function endpoint(array $overrides = []): array
    {
        return $overrides + [
            'actorId' => self::BOT_ID,
            'actorHandle' => self::BOT_HANDLE,
            'allowedActorIds' => [self::ANN['id'], '43'],
            'routes' => [['name' => 'all']],
        ];
    }

    /**
     * A note body of the context adapter with a fresh dedupe key.
     *
     * @param array{id: string, name?: string|null}|null $actor
     * @param array<string, bool|null>                   $facts      merged over {@see self::CLEAN}
     * @param array<string, string|int|bool>             $attributes
     */
    public static function note(?array $actor = self::ANN, array $facts = [], array $attributes = [], string $type = 'note'): string
    {
        return ContextTestAdapter::body('note-'.bin2hex(random_bytes(6)), $actor, $facts + self::CLEAN, $attributes, $type, ['text' => 'payload-must-not-be-logged @'.self::BOT_HANDLE]);
    }

    /**
     * @return iterable<string, array{IntakeCase}>
     */
    public static function rows(): iterable
    {
        $routed = IntakeExpectation::routed('all');
        $handed = IntakeExpectation::handedOver();
        $ignored = IntakeExpectation::ignored(...);

        yield 'mention by an allowed actor' => [IntakeCase::context(self::endpoint(), self::note(), $routed, $handed)];
        yield 'own identity' => [IntakeCase::context(self::endpoint(), self::note(['id' => self::BOT_ID, 'name' => 'Bot']), $ignored(IgnoreReason::OwnActor), $ignored(IgnoreReason::OwnActor))];
        yield 'own identity beats every other filter' => [IntakeCase::context(
            self::endpoint(['allowedActorIds' => []]),
            self::note(['id' => self::BOT_ID], ['systemGenerated' => true, 'edit' => true, 'confidential' => true, 'mentionsEndpoint' => false]),
            $ignored(IgnoreReason::OwnActor),
            $ignored(IgnoreReason::OwnActor),
        )];
        yield 'own identity under another name' => [IntakeCase::context(self::endpoint(), self::note(['id' => self::BOT_ID, 'name' => 'Renamed Bot']), $ignored(IgnoreReason::OwnActor), $ignored(IgnoreReason::OwnActor))];
        yield 'system generated' => [IntakeCase::context(self::endpoint(), self::note(facts: ['systemGenerated' => true]), $ignored(IgnoreReason::SystemGenerated), $handed)];
        yield 'edit' => [IntakeCase::context(self::endpoint(), self::note(facts: ['edit' => true]), $ignored(IgnoreReason::Edit), $handed)];
        yield 'not mentioned' => [IntakeCase::context(self::endpoint(), self::note(facts: ['mentionsEndpoint' => false]), $ignored(IgnoreReason::NotMentioned), $handed)];
        yield 'confidential or internal' => [IntakeCase::context(self::endpoint(), self::note(facts: ['confidential' => true]), $ignored(IgnoreReason::Confidential), $handed)];
        yield 'actor not on the allowlist, with mention' => [IntakeCase::context(self::endpoint(), self::note(self::STRANGER), $ignored(IgnoreReason::ActorNotAllowed), $handed)];
        yield 'several filters: system generated first' => [IntakeCase::context(
            self::endpoint(),
            self::note(self::STRANGER, ['systemGenerated' => true, 'edit' => true, 'confidential' => true, 'mentionsEndpoint' => false]),
            $ignored(IgnoreReason::SystemGenerated),
            $handed,
        )];
        yield 'several filters: edit before not mentioned' => [IntakeCase::context(self::endpoint(), self::note(facts: ['edit' => true, 'mentionsEndpoint' => false]), $ignored(IgnoreReason::Edit), $handed)];
        yield 'stranger without mention: not mentioned' => [IntakeCase::context(self::endpoint(), self::note(self::STRANGER, ['mentionsEndpoint' => false]), $ignored(IgnoreReason::NotMentioned), $handed)];
        yield 'confidential from outside the allowlist: confidential' => [IntakeCase::context(self::endpoint(), self::note(self::STRANGER, ['confidential' => true]), $ignored(IgnoreReason::Confidential), $handed)];
        yield 'empty allowlist' => [IntakeCase::context(self::endpoint(['allowedActorIds' => []]), self::note(), $ignored(IgnoreReason::ActorNotAllowed), $handed)];
        yield 'renamed actor with the same id' => [IntakeCase::context(self::endpoint(), self::note(['id' => self::ANN['id'], 'name' => 'Ann Renamed']), $routed, $handed)];
        yield 'other id with a reused name' => [IntakeCase::context(self::endpoint(), self::note(['id' => '99', 'name' => self::ANN['name']]), $ignored(IgnoreReason::ActorNotAllowed), $handed)];
        yield 'allowlist compares ids as strings' => [IntakeCase::context(self::endpoint(['allowedActorIds' => ['042']]), self::note(), $ignored(IgnoreReason::ActorNotAllowed), $handed)];
        yield 'no actor' => [IntakeCase::context(self::endpoint(), self::note(null), $ignored(IgnoreReason::ActorNotAllowed), $handed)];
        yield 'unknown facts trigger no filter' => [IntakeCase::context(
            self::endpoint(),
            ContextTestAdapter::body('unknown-'.bin2hex(random_bytes(6)), self::ANN),
            $routed,
            $handed,
        )];
        yield 'endpoint without own identity' => [IntakeCase::context(self::endpoint(['actorId' => null, 'allowedActorIds' => [self::BOT_ID]]), self::note(['id' => self::BOT_ID]), $routed, $handed)];
        yield 'no route' => [IntakeCase::context(self::endpoint(['routes' => []]), self::note(), $ignored(IgnoreReason::NoRoute), $handed)];
        yield 'no route of the event type' => [IntakeCase::context(self::endpoint(['routes' => [['name' => 'pushes', 'eventType' => 'push']]]), self::note(), $ignored(IgnoreReason::NoRoute), $handed)];
        yield 'only an inactive route' => [IntakeCase::context(self::endpoint(['routes' => [['name' => 'off', 'active' => false]]]), self::note(), $ignored(IgnoreReason::NoRoute), $handed)];
        yield 'route by type and attribute, in priority order' => [IntakeCase::context(
            self::endpoint(['routes' => [
                ['name' => 'fallback', 'priority' => 9],
                ['name' => 'issue-notes', 'eventType' => 'note', 'filters' => ['noteable_type' => 'Issue'], 'priority' => 1],
                ['name' => 'mr-notes', 'eventType' => 'note', 'filters' => ['noteable_type' => 'MergeRequest', 'project_id' => 7], 'priority' => 2],
            ]]),
            self::note(attributes: ['noteable_type' => 'MergeRequest', 'project_id' => 7]),
            IntakeExpectation::routed('mr-notes'),
            $handed,
        )];
        yield 'route filter on an integer attribute' => [IntakeCase::context(
            self::endpoint(['routes' => [['name' => 'project-7', 'filters' => ['project_id' => 7]]]]),
            self::note(attributes: ['project_id' => 7, 'noteable_type' => '7']),
            IntakeExpectation::routed('project-7'),
            $handed,
        )];
        yield 'route filter: string "7" is not 7' => [IntakeCase::context(
            self::endpoint(['routes' => [['name' => 'project-7', 'filters' => ['noteable_type' => 'Issue', 'project_id' => 7]]]]),
            ContextTestAdapter::body('strict-'.bin2hex(random_bytes(6)), self::ANN, self::CLEAN, ['noteable_type' => 'Issue', 'project_id' => '7']),
            $ignored(IgnoreReason::NoRoute),
            $handed,
        )];
        yield 'wrong token' => [new IntakeCase(self::endpoint(), IntakeCase::headers('wrong-token-0123456789abcdefghijklmnopq'), self::note(), IntakeExpectation::rejected(401), IntakeExpectation::rejected(401))];
        yield 'inactive endpoint' => [IntakeCase::context(self::endpoint(['active' => false]), self::note(), IntakeExpectation::rejected(404), IntakeExpectation::rejected(404))];
        yield 'sample source without actor and facts' => [new IntakeCase(
            self::endpoint(['sourceType' => ActorlessTestAdapter::SOURCE, 'routes' => [['name' => 'todos', 'filters' => ['recording_type' => 'Todo']]]]),
            ['Content-Type' => 'application/json'],
            '{"id":'.random_int(1, \PHP_INT_MAX >> 1).',"kind":"todo_created","recording":{"id":9,"type":"Todo"},"bucket":{"id":5}}',
            $ignored(IgnoreReason::ActorNotAllowed),
            $handed,
            IntakeCase::SECRET,
        )];
        yield 'sample source, wrong path secret' => [new IntakeCase(
            self::endpoint(['sourceType' => ActorlessTestAdapter::SOURCE]),
            [],
            '{"id":1,"kind":"todo_created"}',
            IntakeExpectation::rejected(401),
            IntakeExpectation::rejected(401),
            'wrong-path-secret-0123456789abcdefghijkl',
        )];
        // Classifier fallback: only for an event no route rule matched, only
        // with an agent on the endpoint and a classifier in the container;
        // the mode handler is unchanged.
        $noRule = ['routes' => [['name' => 'pushes', 'eventType' => 'push']], 'classifierAgent' => self::CLASSIFIER_AGENT];
        yield 'classifier: no rule, agent, classifier available' => [IntakeCase::context(
            self::endpoint($noRule),
            self::note(attributes: self::CLASSIFIER_ATTRIBUTES),
            IntakeExpectation::classifying()->withAttributes(self::CLASSIFIER_ATTRIBUTES),
            $handed,
            classifierAvailable: true,
        )];
        yield 'classifier: a rule matches first' => [IntakeCase::context(
            self::endpoint(['classifierAgent' => self::CLASSIFIER_AGENT]),
            self::note(attributes: self::CLASSIFIER_ATTRIBUTES),
            $routed->withAttributes(self::CLASSIFIER_ATTRIBUTES),
            $handed,
            classifierAvailable: true,
        )];
        yield 'classifier: no rule, agent, no classifier available' => [IntakeCase::context(
            self::endpoint($noRule),
            self::note(attributes: self::CLASSIFIER_ATTRIBUTES),
            $ignored(IgnoreReason::NoRoute)->withAttributes(self::CLASSIFIER_ATTRIBUTES),
            $handed,
        )];
        yield 'classifier: no rule, no agent, classifier available' => [IntakeCase::context(
            self::endpoint(['routes' => [['name' => 'pushes', 'eventType' => 'push']]]),
            self::note(attributes: self::CLASSIFIER_ATTRIBUTES),
            $ignored(IgnoreReason::NoRoute)->withAttributes(self::CLASSIFIER_ATTRIBUTES),
            $handed,
            classifierAvailable: true,
        )];
        yield 'classifier: a filtered event is not classified' => [IntakeCase::context(
            self::endpoint($noRule),
            self::note(facts: ['mentionsEndpoint' => false], attributes: self::CLASSIFIER_ATTRIBUTES),
            $ignored(IgnoreReason::NotMentioned)->withAttributes(self::CLASSIFIER_ATTRIBUTES),
            $handed,
            classifierAvailable: true,
        )];
        yield 'plain adapter without context' => [new IntakeCase(
            self::endpoint(['sourceType' => 'passthrough']),
            IntakeCase::headers(),
            '{"plain":"'.bin2hex(random_bytes(6)).'"}',
            $ignored(IgnoreReason::ActorNotAllowed),
            $handed,
        )];
    }
}

// - revised 2026-12-08 (rows of the classifier fallback)
