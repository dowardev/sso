<?php

// SPDX-License-Identifier: AGPL-3.0-only

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class SsoClient extends Model
{
    use HasFactory;

    protected $fillable = [
        'name',
        'client_id',
        'client_secret',
        'redirect_url',
        'allowed_origins',
        'grant_types',
        'allowed_scopes',
        'claim_overrides',
        'active',
    ];

    protected $casts = [
        'active' => 'boolean',
        'allowed_origins' => 'array',
        'grant_types' => 'array',
        'allowed_scopes' => 'array',
        'claim_overrides' => 'array',
    ];

    protected $hidden = [
        'client_secret',
        'client_secret_hash',
    ];

    /**
     * The client secret is never stored: assigning it stores its hash and
     * leaves the column empty, so a database dump cannot be replayed against
     * the token endpoint.
     *
     * The hash is SHA-256 over the raw secret. OAuth client secrets are
     * high-entropy random strings (see the factory), so a fast digest is the
     * right trade-off here: a password KDF would add latency to every token
     * request without adding resistance to a brute force over a random
     * 48-character secret.
     */
    public function setClientSecretAttribute(?string $value): void
    {
        if ($value === null || $value === '') {
            $this->attributes['client_secret_hash'] = null;
            $this->attributes['client_secret'] = null;

            return;
        }

        $this->attributes['client_secret_hash'] = self::hashSecret($value);
        $this->attributes['client_secret'] = null;
    }

    public static function hashSecret(string $secret): string
    {
        return hash('sha256', $secret);
    }

    /**
     * Whether this client has a secret at all. A secret is what makes a
     * client confidential per RFC 6749 §2.1.1, so its absence is the only
     * signal the framework has. Rows written before the hashing change keep
     * the plaintext in `client_secret` until they authenticate for the first
     * time, so both columns are checked.
     */
    public function hasSecret(): bool
    {
        if (is_string($this->client_secret_hash) && $this->client_secret_hash !== '') {
            return true;
        }

        return is_string($this->client_secret) && $this->client_secret !== '';
    }

    /**
     * Constant-time comparison of a submitted secret against the stored one.
     *
     * Both sides are hashed first, so the comparison leaks neither the value
     * nor the length of the secret.
     *
     * While a legacy plaintext is still present it is the source of truth:
     * it is the newer write (a secret rotated by the previous code release
     * between the migration and this deploy), while the digest may still
     * hold the old secret. The plaintext is therefore compared against the
     * digest of the submitted secret, and on a match it is re-hashed and
     * dropped, so the digest converges to the live secret.
     *
     * Only when no plaintext is present does the digest alone decide.
     */
    public function secretMatches(?string $submitted): bool
    {
        if (! is_string($submitted) || $submitted === '') {
            return false;
        }

        $candidate = self::hashSecret($submitted);

        if (is_string($this->client_secret) && $this->client_secret !== '') {
            if (! hash_equals(self::hashSecret($this->client_secret), $candidate)) {
                return false;
            }

            // The match proves the plaintext is the live secret: re-hash it
            // and drop the plaintext.
            $this->upgradeLegacySecret();

            return true;
        }

        if (is_string($this->client_secret_hash) && $this->client_secret_hash !== '') {
            return hash_equals($this->client_secret_hash, $candidate);
        }

        return false;
    }

    /**
     * Drop the legacy plaintext of a row that still carries one, keeping only
     * its hash. Called after a successful authentication, which is the point
     * where the hash is proven to work.
     */
    public function upgradeLegacySecret(): void
    {
        if (! is_string($this->client_secret) || $this->client_secret === '') {
            return;
        }

        $this->attributes['client_secret_hash'] = self::hashSecret($this->client_secret);
        $this->attributes['client_secret'] = null;

        $this->save();
    }

    public function sessions()
    {
        return $this->hasMany(UserSession::class);
    }

    /**
     * Scopes this client is allowed to request. Falls back to the OIDC core
     * + offline_access set advertised in the discovery doc when the column
     * is null, which only happens for rows predating the LBDS-303 migration.
     */
    public function effectiveAllowedScopes(): array
    {
        $scopes = $this->allowed_scopes;

        if (is_array($scopes) && ! empty($scopes)) {
            return $scopes;
        }

        return ['openid', 'profile', 'email', 'offline_access'];
    }

    /**
     * A client is "public" when it has no client_secret — the secret
     * is what makes a client confidential per RFC 6749 §2.1.1, so its
     * absence is the only signal the framework has. Public clients
     * must use PKCE; confidential clients may, but do not have to.
     */
    public function isPublic(): bool
    {
        return ! $this->hasSecret();
    }

    /**
     * Per-client claim overrides applied on top of the standard OIDC claim
     * set in both the id_token and /oauth/userinfo responses. Shape:
     *
     *   {
     *     "extra_claims": {
     *       "<claim_name>": "<value | user.<field>>",
     *       ...
     *     }
     *   }
     *
     * Values starting with `user.` are resolved from the User model (e.g.
     * `user.email` -> $user->email); anything else is emitted as a literal
     * string. The returned shape is always an array, even when the column
     * is null, so consumers can iterate without null-guards.
     *
     * @return array{extra_claims: array<string, string>}
     */
    public function effectiveClaimOverrides(): array
    {
        $overrides = $this->claim_overrides;

        if (! is_array($overrides)) {
            return ['extra_claims' => []];
        }

        $extra = $overrides['extra_claims'] ?? [];

        if (! is_array($extra)) {
            return ['extra_claims' => []];
        }

        return ['extra_claims' => $extra];
    }
}
