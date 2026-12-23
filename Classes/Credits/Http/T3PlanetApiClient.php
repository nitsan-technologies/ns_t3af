<?php

declare(strict_types=1);

/*
 * This file is part of the "AI Foundation for TYPO3" (ns_t3af) extension.
 *
 * (c) T3Planet / NITSAN Technologies <support@t3planet.de>
 *
 * SPDX-License-Identifier: GPL-2.0-or-later
 *
 * This program is free software: you can redistribute it and/or modify it
 * under the terms of the GNU General Public License, either version 2 of the
 * License, or (at your option) any later version.
 *
 * For the full copyright and license information, please read the LICENSE
 * file that was distributed with this source code.
 */

namespace NITSAN\NsT3AF\Credits\Http;

use NITSAN\NsT3AF\Api\AiOptions;
use NITSAN\NsT3AF\Credits\CreditsFeatureKeyCatalog;
use NITSAN\NsT3AF\Credits\Service\CreditsCatalogLanguageResolver;
use NITSAN\NsT3AF\Credits\Service\CreditsMetaJsonBuilder;

/**
 * Thin wrapper for v1 T3Planet Credits endpoints.
 *
 * @internal
 */
class T3PlanetApiClient
{
    public function __construct(
        private readonly T3PlanetHttpClient $http,
    ) {}

    /**
     * Instant IP-bound trial token (POST /API/AI/Token.php with no license_keys).
     *
     * @param array{name?: string, email?: string} $contact
     *
     * @return array<string, mixed>
     */
    public function issueTrialToken(?string $declaredIp = null, array $contact = []): array
    {
        $body = [];
        if ($declaredIp !== null && trim($declaredIp) !== '') {
            $body['declared_ip'] = trim($declaredIp);
        }
        self::appendContactFields($body, $contact);

        return $this->http->postJson('Token', $body);
    }

    /**
     * Rotate IP-bound Bearer secret; requires current token + same server IP.
     *
     * @param array{name?: string, email?: string} $contact
     *
     * @return array<string, mixed>
     */
    public function refreshBearerToken(#[\SensitiveParameter] string $bearerToken, string $domain = '', array $contact = []): array
    {
        $body = [];
        if ($domain !== '') {
            $body['domain'] = $domain;
        }
        self::appendContactFields($body, $contact);

        return $this->http->postJson('RefreshToken', $body, $bearerToken);
    }

    /**
     * Write-once bind of server-observed IP onto the current Bearer (legacy migration).
     *
     * @return array<string, mixed>
     */
    public function bindIp(#[\SensitiveParameter] string $bearerToken, string $domain = ''): array
    {
        $body = [];
        if ($domain !== '') {
            $body['domain'] = $domain;
        }

        return $this->http->postJson('BindIp', $body, $bearerToken);
    }

    /**
     * Opt-in/out of IP enforcement on the Credits account (POST /API/AI/SetIpLock.php).
     *
     * @return array<string, mixed>
     */
    public function setIpLock(
        #[\SensitiveParameter]
        string $bearerToken,
        bool $enable,
        string $domain = '',
        ?string $declaredIp = null,
    ): array {
        $body = ['enable' => $enable];
        if ($domain !== '') {
            $body['domain'] = $domain;
        }
        if ($declaredIp !== null && trim($declaredIp) !== '') {
            $body['declared_ip'] = trim($declaredIp);
        }

        return $this->http->postJson('SetIpLock', $body, $bearerToken);
    }

    /**
     * @deprecated License-anchored mint; server still accepts this during rollout.
     *
     * @return array<string, mixed>
     */
    public function issueToken(#[\SensitiveParameter] string $licenseKeys, string $domain): array
    {
        return $this->http->postJson('Token', [
            'license_keys' => $licenseKeys,
            'domain' => $domain,
        ]);
    }

    /**
     * Registers additional licence keys on an existing Bearer pool (backend-only).
     *
     * @return array<string, mixed>
     */
    public function attachLicenses(string $domain, #[\SensitiveParameter] string $licenseKeys, #[\SensitiveParameter] string $bearerToken): array
    {
        return $this->http->postJson('AttachLicenses', [
            'domain' => $domain,
            'license_keys' => $licenseKeys,
        ], $bearerToken);
    }

    /**
     * @return array<string, mixed>
     */
    public function balance(string $domain, #[\SensitiveParameter] string $bearerToken, ?string $ifNoneMatch = null): array
    {
        $result = $this->http->postJsonWithStatus('Balance', ['domain' => $domain], $bearerToken, $ifNoneMatch);
        if ($result['status'] === 304) {
            return ['not_modified' => true];
        }

        return $result['body'] ?? [];
    }

    /**
     * @return array<string, mixed>
     */
    public function currentPlan(string $domain, #[\SensitiveParameter] string $bearerToken, ?string $ifNoneMatch = null): array
    {
        $result = $this->http->postJsonWithStatus('CurrentPlan', ['domain' => $domain], $bearerToken, $ifNoneMatch);
        if ($result['status'] === 304) {
            return ['not_modified' => true];
        }

        return $result['body'] ?? [];
    }

    /**
     * @return array<string, mixed>
     */
    public function features(
        string $domain,
        #[\SensitiveParameter]
        string $bearerToken,
        string $language = CreditsCatalogLanguageResolver::EN,
        ?string $ifNoneMatch = null,
    ): array {
        $result = $this->http->postJsonWithStatus('Features', [
            'domain' => $domain,
            'language' => CreditsCatalogLanguageResolver::normalize($language),
        ], $bearerToken, $ifNoneMatch);
        if ($result['status'] === 304) {
            return ['not_modified' => true];
        }

        return $result['body'] ?? [];
    }

    /**
     * @return array{body: array<string, mixed>, etag: ?string}
     */
    public function products(
        string $domain,
        #[\SensitiveParameter]
        string $bearerToken,
        string $redirectTo,
        string $language = CreditsCatalogLanguageResolver::EN,
        ?string $ifNoneMatch = null,
    ): array {
        $body = [
            'domain' => $domain,
            'language' => CreditsCatalogLanguageResolver::normalize($language),
        ];
        if ($redirectTo !== '') {
            $body['redirect_to'] = $redirectTo;
            $body['backend_url'] = $redirectTo;
        }

        $result = $this->http->postJsonWithStatus('Products', $body, $bearerToken, $ifNoneMatch);
        if ($result['status'] === 304) {
            return ['body' => ['not_modified' => true], 'etag' => $result['etag']];
        }

        return ['body' => $result['body'] ?? [], 'etag' => $result['etag']];
    }

    /**
     * Paginated ledger (debits + credits) for local receipt mirror sync.
     *
     * @return array<string, mixed>
     */
    public function history(
        string $domain,
        #[\SensitiveParameter]
        string $bearerToken,
        string $entryType = 'all',
        int $page = 1,
        int $perPage = 20,
    ): array {
        return $this->http->postJson('History', [
            'domain' => $domain,
            'entry_type' => $entryType,
            'page' => max(1, $page),
            'per_page' => max(1, $perPage),
        ], $bearerToken);
    }

    /**
     * @param array<string, mixed> $metaJson
     * @param 'charge'|'embed'     $endpoint
     *
     * @return array<string, mixed>
     */
    public function estimate(
        string $domain,
        string $featureKey,
        array $metaJson,
        #[\SensitiveParameter]
        string $bearerToken,
        string $endpoint = 'charge',
    ): array {
        return $this->http->postJson('Estimate', $this->withCallerAttribution([
            'domain' => $domain,
            'feature_key' => $featureKey,
            'meta_json' => $metaJson,
            'endpoint' => $endpoint === 'embed' ? 'embed' : 'charge',
        ], $metaJson), $bearerToken);
    }

    /**
     * @param array<string, mixed> $metaJson
     * @return array<string, mixed>
     */
    public function charge(
        string $domain,
        string $requestUuid,
        string $featureKey,
        array $metaJson,
        #[\SensitiveParameter]
        string $bearerToken,
        ?AiOptions $options = null,
    ): array {
        return $this->http->postJson('Charge', $this->withCallerAttribution([
            'domain' => $domain,
            'request_uuid' => $requestUuid,
            'feature_key' => $featureKey,
            'meta_json' => $metaJson,
        ], $metaJson, $options), $bearerToken, null, self::callTimeout($options));
    }

    /**
     * Per-call limit ({@see AiOptions::$timeoutSeconds}) in whole seconds; null = client default.
     */
    private static function callTimeout(?AiOptions $options): ?int
    {
        $seconds = $options?->timeoutSeconds;

        return $seconds !== null && $seconds > 0 ? max(1, (int) ceil($seconds)) : null;
    }

    /**
     * @param array<string, mixed> $metaJson
     * @return array<string, mixed>
     */
    public function embed(
        string $domain,
        string $requestUuid,
        string $featureKey,
        array $metaJson,
        #[\SensitiveParameter]
        string $bearerToken,
        ?AiOptions $options = null,
    ): array {
        return $this->http->postJson('Embed', $this->withCallerAttribution([
            'domain' => $domain,
            'request_uuid' => $requestUuid,
            'feature_key' => $featureKey !== '' ? $featureKey : 'embedding',
            'meta_json' => $metaJson,
        ], $metaJson, $options), $bearerToken);
    }

    /**
     * Text-to-speech synthesis via Speak.php. Returns a JSON envelope carrying
     * base64-encoded audio plus the standard credits/charged fields.
     *
     * @param array<string, mixed> $metaJson
     * @return array<string, mixed>
     */
    public function speak(
        string $domain,
        string $requestUuid,
        string $featureKey,
        array $metaJson,
        #[\SensitiveParameter]
        string $bearerToken,
        ?string $extensionKey = null,
    ): array {
        $body = [
            'domain' => $domain,
            'request_uuid' => $requestUuid,
            'feature_key' => $featureKey !== '' ? $featureKey : 'text_to_speech',
            'meta_json' => $metaJson,
        ];
        $extensionKey = trim((string) ($extensionKey ?? ($metaJson['extension_key'] ?? '')));
        if ($extensionKey !== '') {
            $body['extension_key'] = $extensionKey;
        }

        return $this->http->postSpeakJson($body, $bearerToken);
    }

    /**
     * Image generation via Image.php. Returns a JSON envelope carrying image
     * payloads plus the standard credits/charged fields.
     *
     * @param array<string, mixed> $metaJson
     * @return array<string, mixed>
     */
    public function generateImage(
        string $domain,
        string $requestUuid,
        string $featureKey,
        array $metaJson,
        #[\SensitiveParameter]
        string $bearerToken,
        ?string $extensionKey = null,
    ): array {
        $body = [
            'domain' => $domain,
            'request_uuid' => $requestUuid,
            'feature_key' => $featureKey !== '' ? $featureKey : CreditsFeatureKeyCatalog::IMAGE_GENERATE,
            'meta_json' => $metaJson,
        ];
        $extensionKey = trim((string) ($extensionKey ?? ($metaJson['extension_key'] ?? '')));
        if ($extensionKey !== '') {
            $body['extension_key'] = $extensionKey;
        }

        return $this->http->postImageJson($body, $bearerToken);
    }

    /**
     * Duplicates caller `extension_key` at top level when present (server may persist it later).
     *
     * @param array<string, mixed>      $body
     * @param array<string, mixed>      $metaJson
     * @return array<string, mixed>
     */
    private function withCallerAttribution(array $body, array $metaJson, ?AiOptions $options = null): array
    {
        $extensionKey = '';
        if ($options !== null) {
            $extensionKey = CreditsMetaJsonBuilder::callerExtensionKey($options);
        }
        if ($extensionKey === '') {
            $extensionKey = trim((string) ($metaJson['extension_key'] ?? ''));
        }
        if ($extensionKey !== '') {
            $body['extension_key'] = $extensionKey;
        }

        return $body;
    }

    /**
     * @param array<string, mixed> $metaJson
     * @return \Generator<int, string, mixed, void>
     */
    public function stream(
        string $domain,
        string $requestUuid,
        string $featureKey,
        array $metaJson,
        #[\SensitiveParameter]
        string $bearerToken,
        ?AiOptions $options = null,
    ): \Generator {
        return $this->http->stream('Stream', $this->withCallerAttribution([
            'domain' => $domain,
            'request_uuid' => $requestUuid,
            'feature_key' => $featureKey,
            'meta_json' => $metaJson,
        ], $metaJson, $options), $bearerToken);
    }

    /**
     * @return array<string, mixed>
     */
    public function abort(string $domain, string $requestUuid, #[\SensitiveParameter] string $bearerToken): array
    {
        return $this->http->postJson('Abort', [
            'domain' => $domain,
            'request_uuid' => $requestUuid,
        ], $bearerToken);
    }

    /**
     * Redeem an emailed claim code for the account's Bearer (POST /API/AI/ClaimToken.php).
     *
     * For a customer who bought AI Credits on the website before installing TYPO3, and for one
     * recovering an account after a site rebuild. Deliberately unauthenticated — there is no
     * bearer to send yet; the claim code is the credential.
     *
     * @param array{name?: string, email?: string} $contact
     *
     * @return array<string, mixed>
     */
    public function claimToken(#[\SensitiveParameter] string $claimCode, ?string $declaredIp = null, array $contact = []): array
    {
        $body = ['claim_code' => trim($claimCode)];
        if ($declaredIp !== null && trim($declaredIp) !== '') {
            $body['declared_ip'] = trim($declaredIp);
        }
        self::appendContactFields($body, $contact);

        return $this->http->postJson('ClaimToken', $body);
    }

    /**
     * Ask for a fresh claim code (POST /API/AI/RequestClaimCode.php).
     *
     * The code is only ever sent to the address already stored on the account, and the server
     * answers identically whether or not an account exists — so the response says nothing about
     * whether the address is registered, and the UI must not imply otherwise.
     *
     * @return array<string, mixed>
     */
    public function requestClaimCode(string $email): array
    {
        return $this->http->postJson('RequestClaimCode', ['email' => trim($email)]);
    }

    /**
     * @param array<string, mixed> $body
     * @param array{name?: string, email?: string} $contact
     */
    private static function appendContactFields(array &$body, array $contact): void
    {
        if (isset($contact['name']) && trim((string) $contact['name']) !== '') {
            $body['name'] = trim((string) $contact['name']);
        }
        if (isset($contact['email']) && trim((string) $contact['email']) !== '') {
            $body['email'] = trim((string) $contact['email']);
        }
    }
}
