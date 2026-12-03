<?php

// file generated with AI assistance: Claude Code - 2026-12-03 18:42:09 UTC

declare(strict_types=1);

namespace Dmstr\Webhook\Tests\Kernel;

use Dmstr\Webhook\Adapter\AbstractWebhookParser;
use Dmstr\Webhook\Adapter\AsWebhookAdapter;
use Dmstr\Webhook\Adapter\VerificationStrategy;
use Dmstr\Webhook\Model\AttributeKind;
use Dmstr\Webhook\Model\FilterAttributes;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\RemoteEvent\RemoteEvent;
use Symfony\Component\Webhook\Exception\RejectWebhookException;

/**
 * Test-only adapter of the source {@see self::SOURCE} that declares one
 * filter attribute of each kind ({@see self::ATTRIBUTES}), so route rules
 * can be validated against a declaration; the bundle's own adapters declare
 * none. Enabled in {@see TestKernel::ADAPTERS}. It accepts no delivery.
 */
#[AsWebhookAdapter(self::SOURCE)]
final class FilterAttributesTestAdapter extends AbstractWebhookParser
{
    public const string SOURCE = 'test_filters';

    /** Kind by attribute name, as {@see self::filterAttributes()} declares them. */
    public const array ATTRIBUTES = [
        'noteable_type' => AttributeKind::String,
        'project_id' => AttributeKind::Integer,
        'confidential' => AttributeKind::Boolean,
    ];

    public function verificationStrategy(): VerificationStrategy
    {
        return VerificationStrategy::HeaderToken;
    }

    public function filterAttributes(): FilterAttributes
    {
        return new FilterAttributes(self::ATTRIBUTES);
    }

    protected function doParse(Request $request, #[\SensitiveParameter] string $secret): RemoteEvent
    {
        throw new RejectWebhookException(401, 'The test adapter accepts no delivery.');
    }
}
