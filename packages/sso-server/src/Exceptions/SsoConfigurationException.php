<?php

// SPDX-License-Identifier: AGPL-3.0-only

namespace Dowardev\SsoServer\Exceptions;

use RuntimeException;

class SsoConfigurationException extends RuntimeException
{
    public function __construct(string $message = '')
    {
        parent::__construct($message);
    }

    /**
     * The consumer has no service credential, so it cannot resolve roles.
     *
     * The role lookup runs over the service channel only: the user's own
     * token cannot be used for it, because the SSO binds that token to the
     * DPoP key that only the browser holds. A missing credential is a
     * deployment fault, so it is reported as such instead of being answered
     * with a fallback that fails for every DPoP-bound token.
     */
    public static function missingServiceCredential(string $clientId): self
    {
        return new self(
            "The SSO service credential is not configured for client {$clientId}: "
            .'set SSO_CLIENT_SECRET (or sso.client_secret). The client must be confidential '
            .'and its grant_types must allow client_credentials. Role resolution runs over '
            .'the service channel only and never forwards the user token to /me.'
        );
    }
}
