<?php

namespace App\Feeds\Operators;

use App\Feeds\Contracts\OperatorAdapter;

/**
 * Config-driven operator integration. Available only when the operator-supplied settings for the
 * selected mode are present. No operator endpoints are hard-coded anywhere in this application.
 */
class ConfiguredOperatorAdapter implements OperatorAdapter
{
    /**
     * @param  array<string, mixed>  $config
     */
    public function __construct(private string $key, private array $config) {}

    public function platformKey(): string
    {
        return $this->key;
    }

    public function displayName(): string
    {
        return (string) $this->config['name'];
    }

    public function mode(): ?string
    {
        $mode = $this->config['mode'] ?? null;

        return in_array($mode, ['shared_feed', 'account_linked'], true) ? $mode : null;
    }

    public function isAvailable(): bool
    {
        return $this->unavailableReason() === null;
    }

    public function unavailableReason(): ?string
    {
        $mode = $this->mode();

        if ($mode === null) {
            return 'No integration documentation or credentials have been supplied for this operator.';
        }

        if ($mode === 'shared_feed' && blank($this->config['ingest_secret'] ?? null)) {
            return 'Shared feed selected but no ingest secret is configured on the server.';
        }

        if ($mode === 'account_linked') {
            $oauth = $this->config['oauth'] ?? [];

            foreach (['authorize_url', 'token_url', 'client_id', 'client_secret', 'redirect_uri'] as $required) {
                if (blank($oauth[$required] ?? null)) {
                    return "Account-linked mode is missing the operator's {$required} setting.";
                }
            }

            if (blank($this->config['ingest_secret'] ?? null)) {
                return 'Account-linked mode has no feed delivery configured (ingest secret missing).';
            }
        }

        return null;
    }

    /**
     * @return array<string, string>
     */
    public function rooms(): array
    {
        return $this->config['rooms'] ?? [];
    }

    public function ingestSecret(): ?string
    {
        return $this->config['ingest_secret'] ?? null;
    }

    /**
     * @return array<string, string|null>
     */
    public function oauthConfig(): array
    {
        return $this->config['oauth'] ?? [];
    }
}
