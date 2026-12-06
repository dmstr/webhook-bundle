<?php

// file generated with AI assistance: Claude Code - 2026-12-05 23:08:54 UTC

declare(strict_types=1);

namespace Dmstr\Webhook\Process;

/**
 * Why a call of the process engine failed: the only thing a
 * {@see ProcessEngineException} carries. The values are short, stable
 * strings, part of the public contract of the bundle (they may be stored as
 * the reason of an event), and never contain text of the engine, the
 * transport, a secret or a payload.
 *
 * The connection is checked before the engine is asked:
 *  - {@see self::ConnectionMissing}: no connection (e.g. the endpoint has no
 *    Flowable connection, or it was deleted);
 *  - {@see self::ConnectionWrongType}: the connection is of another type
 *    than the engine needs (`flowable`);
 *  - {@see self::ConnectionInactive}: the connection is switched off;
 *  - {@see self::ConnectionInvalid}: the connection passed these checks,
 *    but no client can be built from it (e.g. no `base_url` or `auth_type`);
 *  - {@see self::SecretUnreadable}: a stored secret of the connection cannot
 *    be decrypted (changed or missing credential key).
 *
 * Then the engine itself:
 *  - {@see self::EnginePortMissing}: the application registers no engine
 *    implementation (e.g. without FlowableBundle in the kernel);
 *  - {@see self::DefinitionNotDeployed}: the engine knows no process
 *    definition of the requested key;
 *  - {@see self::EngineRejected}: the engine refused the request as invalid;
 *  - {@see self::EngineError}: any other answer of the engine, a rejected
 *    login of the connection's credentials included, or an answer of an
 *    unexpected shape;
 *  - {@see self::EngineUnreachable}: no answer (connection refused, timeout).
 */
enum ProcessEngineFailure: string
{
    case ConnectionMissing = 'connection_missing';
    case ConnectionWrongType = 'connection_wrong_type';
    case ConnectionInactive = 'connection_inactive';
    case ConnectionInvalid = 'connection_invalid';
    case SecretUnreadable = 'secret_unreadable';
    case EnginePortMissing = 'engine_port_missing';
    case DefinitionNotDeployed = 'definition_not_deployed';
    case EngineRejected = 'engine_rejected';
    case EngineError = 'engine_error';
    case EngineUnreachable = 'engine_unreachable';
}
