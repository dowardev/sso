<?php

// SPDX-License-Identifier: AGPL-3.0-only

namespace App\Services;

use App\Models\PasskeyCredential;
use App\Models\User;
use App\Support\PasskeyOrigins;
use App\Webauthn\PackedAttestationStatementSupportWithEdDSA;
use Cose\Algorithm\Manager as CoseAlgorithmManager;
use Cose\Algorithm\Signature\ECDSA\ES256;
use Cose\Algorithm\Signature\EdDSA\EdDSA;
use Cose\Algorithm\Signature\RSA\RS256;
use Exception;
use Symfony\Component\Serializer\SerializerInterface;
use Symfony\Component\Uid\Uuid;
use Webauthn\AttestationStatement\AttestationStatementSupportManager;
use Webauthn\AttestationStatement\PackedAttestationStatementSupport;
use Webauthn\AuthenticationExtensions\AuthenticationExtensions;
use Webauthn\AuthenticatorAssertionResponse;
use Webauthn\AuthenticatorAssertionResponseValidator;
use Webauthn\AuthenticatorAttestationResponse;
use Webauthn\AuthenticatorAttestationResponseValidator;
use Webauthn\AuthenticatorSelectionCriteria;
use Webauthn\CeremonyStep\CeremonyStepManager;
use Webauthn\CeremonyStep\CeremonyStepManagerFactory;
use Webauthn\CredentialRecord;
use Webauthn\Denormalizer\WebauthnSerializerFactory;
use Webauthn\PublicKeyCredential;
use Webauthn\PublicKeyCredentialCreationOptions;
use Webauthn\PublicKeyCredentialDescriptor;
use Webauthn\PublicKeyCredentialParameters;
use Webauthn\PublicKeyCredentialRequestOptions;
use Webauthn\PublicKeyCredentialRpEntity;
use Webauthn\PublicKeyCredentialUserEntity;
use Webauthn\TrustPath\EmptyTrustPath;

class PasskeyService
{
    private CeremonyStepManagerFactory $factory;

    private CeremonyStepManager $creationCeremony;

    private CeremonyStepManager $requestCeremony;

    private AuthenticatorAttestationResponseValidator $attestationValidator;

    private AuthenticatorAssertionResponseValidator $assertionValidator;

    private PublicKeyCredentialRpEntity $rpEntity;

    private SerializerInterface $serializer;

    public function __construct()
    {
        $this->factory = new CeremonyStepManagerFactory;

        // Algorithm manager must include EdDSA so CheckSignature can verify
        // Ed25519 (COSE alg -8) credentials. The default factory manager only
        // ships ES256/RS256, which means any EdDSA registration/assertion
        // would throw "Unsupported algorithm" at signature verification time
        // — the exact case the LBDS-257 feature is meant to enable.
        $algorithmManager = CoseAlgorithmManager::create()
            ->add(new EdDSA)
            ->add(ES256::create())
            ->add(RS256::create());
        $this->factory->setAlgorithmManager($algorithmManager);

        // Attestation manager must include PackedAttestationStatementSupport so
        // fmt="packed" attestation (the common YubiKey / Windows Hello /
        // Android Passkey format) can be parsed. NoneAttestationStatementSupport
        // is added automatically by the manager's constructor.
        //
        // We wrap the upstream in `PackedAttestationStatementSupportWithEdDSA`
        // so that the Ed25519 + x5c case (YubiKey 5, Windows Hello TPM,
        // several Android devices) is verified with libsodium. The upstream
        // class is `final` and its `processWithCertificate()` throws
        // `InvalidArgumentException` for EdDSA because OpenSSL cannot verify
        // Ed25519 — see LBDS-286 for the gap and the workaround contract.
        $attestationStatementSupportManager = AttestationStatementSupportManager::create([
            new PackedAttestationStatementSupportWithEdDSA(
                PackedAttestationStatementSupport::create($algorithmManager)
            ),
        ]);
        $this->factory->setAttestationStatementSupportManager($attestationStatementSupportManager);

        // Configure allowed origins (the browser origins driving WebAuthn).
        //
        // The list is the one of the configuration, so the effective list of
        // the running application is observable in a single place and the
        // service cannot drift away from it.
        $appUrl = config('app.url', 'http://localhost:8000');
        $allowedOrigins = config('passkey.allowed_origins');
        if (! is_array($allowedOrigins) || $allowedOrigins === []) {
            $allowedOrigins = PasskeyOrigins::resolve([
                'apiUrl' => $appUrl,
                'frontendUrl' => config('app.frontend_url'),
            ]);
        }
        // The second flag is NOT a wildcard: it accepts the subdomains of the
        // allowed origins and nothing else. An origin that is not in the list
        // is rejected by the library.
        $this->factory->setAllowedOrigins($allowedOrigins, true);

        // Configure relying party ID
        $rpId = config('passkey.rp_id', parse_url($appUrl, PHP_URL_HOST) ?? 'localhost');
        $this->factory->setSecuredRelyingPartyId([$rpId]);

        // Create ceremony managers
        $this->creationCeremony = $this->factory->creationCeremony();
        $this->requestCeremony = $this->factory->requestCeremony();

        // Create validators
        $this->attestationValidator = AuthenticatorAttestationResponseValidator::create($this->creationCeremony);
        $this->assertionValidator = AuthenticatorAssertionResponseValidator::create($this->requestCeremony);

        // Serializer builds/reads web-auth DTOs (options, responses) from JSON.
        // Pass the same attestation manager so packed attestations deserialize.
        $this->serializer = (new WebauthnSerializerFactory(
            $attestationStatementSupportManager
        ))->create();

        // Relying Party Entity
        $this->rpEntity = PublicKeyCredentialRpEntity::create(
            config('app.name', 'SSO Server'),
            $rpId,
            null
        );
    }

    /**
     * Generate registration options for a new passkey.
     *
     * The `prf` extension is enabled at creation time so the authenticator
     * exposes a device-bound PRF secret. The SSO client then wraps the ZKE
     * DEK with a key derived from that secret (HKDF), enabling silent profile
     * refresh gated only by a biometric gesture — never a password.
     *
     * Each entry in $excludeCredentials can be either:
     *   - a string (base64 credential id — legacy; no stored transports used)
     *   - an array {credential_id: string, transports: string[]} produced by
     *     {@see getRegistrationExcludeDescriptors()} so the descriptor carries
     *     whatever transports were registered (incl. `hybrid`).
     */
    public function generateRegistrationOptions(User $user, array $excludeCredentials = []): PublicKeyCredentialCreationOptions
    {
        // web-auth v5 create(string $name, string $id, string $displayName).
        // The entity ID is the WebAuthn userHandle; for ZKE users name/email are
        // null by design, so fall back to a neutral local-only label.
        $userEntity = PublicKeyCredentialUserEntity::create(
            $user->user ?? $user->email ?? ('user-'.$user->id),
            (string) $user->id,
            $user->name ?? $user->user ?? $user->email ?? ('Usuario '.$user->id),
            null
        );

        $excludeDescriptors = [];
        foreach ($excludeCredentials as $cred) {
            $excludeDescriptors[] = $this->buildDescriptor($cred);
        }

        return PublicKeyCredentialCreationOptions::create(
            $this->rpEntity,
            $userEntity,
            $this->generateChallenge(),
            [
                // Order matters: authenticators pick the first alg they support.
                // Modern hardware (YubiKey 5+, Windows Hello, Android Passkeys)
                // prefers Ed25519; older fall back to ES256 / RS256.
                PublicKeyCredentialParameters::create('public-key', -8), // Ed25519
                PublicKeyCredentialParameters::create('public-key', -7), // ES256
                PublicKeyCredentialParameters::create('public-key', -257), // RS256
            ],
            AuthenticatorSelectionCriteria::create(
                AuthenticatorSelectionCriteria::AUTHENTICATOR_ATTACHMENT_PLATFORM,
                AuthenticatorSelectionCriteria::USER_VERIFICATION_REQUIREMENT_REQUIRED,
                AuthenticatorSelectionCriteria::RESIDENT_KEY_REQUIREMENT_REQUIRED
            ),
            null, // attestation
            $excludeDescriptors,
            60000, // timeout 60s
            AuthenticationExtensions::create(['prf' => ['enable' => true]])
        );
    }

    /**
     * Generate authentication options for passkey login.
     *
     * Each entry in $allowCredentials can be either:
     *   - a string (base64 credential id — legacy; treated as no transports
     *     info, so the descriptor is built with an empty transports array and
     *     the serializer omits the field, letting the browser offer every
     *     authenticator it can reach).
     *   - an array {credential_id: string, transports: string[]} produced by
     *     {@see getAuthenticationDescriptors()} so the descriptor carries the
     *     stored transports (incl. `hybrid` for cross-device QR on desktop).
     */
    public function generateAuthenticationOptions(array $allowCredentials = []): PublicKeyCredentialRequestOptions
    {
        $allowDescriptors = [];
        foreach ($allowCredentials as $cred) {
            $allowDescriptors[] = $this->buildDescriptor($cred);
        }

        return PublicKeyCredentialRequestOptions::create(
            $this->generateChallenge(),
            $this->rpEntity->id, // rpId: must equal the rp id used at registration,
            // otherwise the assertion's rpIdHash check fails
            // (registration uses rp->id; the Host header would
            // differ by scheme/port).
            $allowDescriptors,
            AuthenticatorSelectionCriteria::USER_VERIFICATION_REQUIREMENT_PREFERRED,
            null, // timeout
            null // extensions
        );
    }

    /**
     * Serialize web-auth options DTO to the JSON array the client consumes.
     */
    public function serializeOptions(PublicKeyCredentialCreationOptions|PublicKeyCredentialRequestOptions $options): array
    {
        $json = $this->serializer->serialize($options, 'json');

        return json_decode($json, true);
    }

    /**
     * Rehydrate a stored (serialized) creation/request options DTO. The
     * challenge round-trips through serialization, so the exact challenge the
     * client signed is reconstructed.
     */
    public function deserializeOptions(array $data, string $class): PublicKeyCredentialCreationOptions|PublicKeyCredentialRequestOptions
    {
        return $this->serializer->deserialize(json_encode($data), $class, 'json');
    }

    /**
     * Deserialize the client's PublicKeyCredential submission.
     */
    public function deserializePublicKeyCredential(array $data): PublicKeyCredential
    {
        return $this->serializer->deserialize(json_encode($data), PublicKeyCredential::class, 'json');
    }

    /**
     * Verify registration response (attestation) and return CredentialRecord.
     */
    public function verifyRegistrationResponse(
        PublicKeyCredentialCreationOptions $options,
        array $responseData,
        string $host
    ): CredentialRecord {
        $publicKeyCredential = $this->deserializePublicKeyCredential($responseData);

        /** @var AuthenticatorAttestationResponse $response */
        $response = $publicKeyCredential->response;

        return $this->attestationValidator->check($response, $options, $host);
    }

    /**
     * Verify authentication response (assertion) and return the credential record.
     */
    public function verifyAuthenticationResponse(
        PublicKeyCredentialRequestOptions $options,
        array $responseData,
        CredentialRecord $credentialRecord,
        string $host,
        ?string $userHandle = null
    ): CredentialRecord {
        $publicKeyCredential = $this->deserializePublicKeyCredential($responseData);

        /** @var AuthenticatorAssertionResponse $response */
        $response = $publicKeyCredential->response;

        return $this->assertionValidator->check($credentialRecord, $response, $options, $host, $userHandle);
    }

    /**
     * Build a CredentialRecord from a stored PasskeyCredential row.
     */
    public function createCredentialRecord(PasskeyCredential $credential): ?CredentialRecord
    {
        try {
            return CredentialRecord::create(
                base64_decode($credential->credential_id),
                'public-key',
                $credential->transports ?? [],
                'none',
                new EmptyTrustPath,
                Uuid::fromString('00000000-0000-0000-0000-000000000000'),
                base64_decode($credential->public_key),
                $credential->user_handle ?? '',
                0 // counter
            );
        } catch (Exception $e) {
            return null;
        }
    }

    /**
     * Get all stored credential records for a user (multi-passkey).
     */
    public function getUserCredentialRecords(User $user): array
    {
        $records = [];
        foreach ($user->passkeyCredentials as $credential) {
            $record = $this->createCredentialRecord($credential);
            if ($record) {
                $records[] = $record;
            }
        }

        return $records;
    }

    /**
     * Get all stored credential ids (base64) for a user.
     */
    public function getCredentialIds(User $user): array
    {
        return $user->passkeyCredentials()
            ->pluck('credential_id')
            ->all();
    }

    /**
     * Build the per-credential descriptor data for the authentication
     * ceremony. Reading the stored transports (incl. `hybrid`) is what makes
     * cross-device QR login reachable: a desktop Chrome without a local
     * passkey can offer the phone over the hybrid transport when the stored
     * credential was registered with `hybrid` in its transports array. An
     * empty stored-transports array yields a descriptor with no `transports`
     * field after serialization, which lets the browser surface every
     * available authenticator (incl. QR) — the desired fallback for legacy
     * credentials registered before transports were persisted.
     *
     * @return list<array{credential_id: string, transports: list<string>}>
     */
    public function getAuthenticationDescriptors(User $user): array
    {
        $out = [];
        foreach ($user->passkeyCredentials as $credential) {
            $out[] = [
                'credential_id' => $credential->credential_id,
                'transports' => array_values($credential->transports ?? []),
            ];
        }

        return $out;
    }

    /**
     * Build the per-credential descriptor data used as excludeCredentials in
     * the registration ceremony. Symmetric with
     * {@see getAuthenticationDescriptors()}: stored transports are forwarded
     * so the re-enrollment check matches the same transport set the browser
     * was told the credential supports at login. Without this, a hybrid-
     * registered credential could be silently re-registered from the same
     * browser on a platform authenticator.
     *
     * @return list<array{credential_id: string, transports: list<string>}>
     */
    public function getRegistrationExcludeDescriptors(User $user): array
    {
        return $this->getAuthenticationDescriptors($user);
    }

    /**
     * Build a PublicKeyCredentialDescriptor from one of two shapes:
     *   - string: legacy credential id only (no transports info)
     *   - array:  {credential_id: string, transports: string[]}
     *
     * Transport values are filtered against the WebAuthn-known set so a stale
     * or garbage value persisted in the database cannot poison the request.
     * Empty transports are forwarded as an empty array, which the upstream
     * serializer omits from the JSON — letting the browser offer every
     * authenticator it can reach (LBDS-225 scope item 2).
     */
    private function buildDescriptor(string|array $cred): PublicKeyCredentialDescriptor
    {
        if (is_string($cred)) {
            return PublicKeyCredentialDescriptor::create(
                'public-key',
                base64_decode($cred),
                []
            );
        }

        // Guard against a malformed descriptor entry (missing credential_id).
        // Without this, base64_decode(null) emits a deprecation notice and
        // yields an empty string, producing a PublicKeyCredentialDescriptor
        // with id='' that silently fails the assertion. A typo at the call
        // site (or a future caller wiring this directly) would otherwise land
        // in main as a class of invisible 400s on the QR login path.
        if (! isset($cred['credential_id']) || ! is_string($cred['credential_id']) || $cred['credential_id'] === '') {
            throw new \InvalidArgumentException(
                'Passkey descriptor entry is missing a non-empty credential_id'
            );
        }

        $transports = $this->normalizeTransports($cred['transports'] ?? []);

        return PublicKeyCredentialDescriptor::create(
            'public-key',
            base64_decode($cred['credential_id']),
            $transports
        );
    }

    /**
     * @param  array<int, string>|null  $transports
     * @return list<string>
     */
    private function normalizeTransports(?array $transports): array
    {
        if (empty($transports)) {
            return [];
        }

        $allowed = PublicKeyCredentialDescriptor::AUTHENTICATOR_TRANSPORTS;
        $filtered = [];
        foreach ($transports as $t) {
            if (! is_string($t)) {
                continue;
            }
            if (! in_array($t, $allowed, true)) {
                continue;
            }
            if (! in_array($t, $filtered, true)) {
                $filtered[] = $t;
            }
        }

        return $filtered;
    }

    /**
     * Store a new passkey credential (inserts — never overwrites).
     */
    public function storeCredential(User $user, CredentialRecord $record, array $meta = []): PasskeyCredential
    {
        return PasskeyCredential::create([
            'user_id' => $user->id,
            'credential_id' => base64_encode($record->publicKeyCredentialId),
            'public_key' => base64_encode($record->credentialPublicKey),
            // Normalize to the user entity id string (what finish expects); a
            // stray authenticator userHandle would otherwise be persisted and
            // fail the assertion check at login.
            'user_handle' => (string) $user->id,
            'transports' => $meta['transports'] ?? null,
            'device_name' => $meta['device_name'] ?? null,
        ]);
    }

    /**
     * Remove a single credential by its base64 id.
     */
    public function removeCredential(User $user, string $credentialId): void
    {
        PasskeyCredential::where('user_id', $user->id)
            ->where('credential_id', $credentialId)
            ->delete();
    }

    /**
     * Get the relying party entity.
     */
    public function getRelyingPartyEntity(): PublicKeyCredentialRpEntity
    {
        return $this->rpEntity;
    }

    /**
     * Get the creation ceremony manager.
     */
    public function getCreationCeremony(): CeremonyStepManager
    {
        return $this->creationCeremony;
    }

    /**
     * Get the request ceremony manager.
     */
    public function getRequestCeremony(): CeremonyStepManager
    {
        return $this->requestCeremony;
    }

    private function generateChallenge(): string
    {
        return base64_encode(random_bytes(32));
    }
}
