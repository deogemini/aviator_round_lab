<?php

namespace App\Models;

/**
 * Account-linked authorization for an operator. Tokens are encrypted at rest and never serialised.
 */
class PlatformConnection extends LabModel
{
    protected $hidden = ['access_token', 'refresh_token', 'oauth_state'];

    protected function casts(): array
    {
        return [
            'access_token' => 'encrypted',
            'refresh_token' => 'encrypted',
            'token_expires_at' => 'immutable_datetime',
        ];
    }
}
