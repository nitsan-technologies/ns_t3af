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

namespace NITSAN\NsT3AF\Provider\ElevenLabs;

use NITSAN\NsT3AF\Domain\Model\Provider;
use NITSAN\NsT3AF\Provider\Capability;
use NITSAN\NsT3AF\Provider\Contract\AdapterInterface;
use NITSAN\NsT3AF\Provider\Contract\VerifyResult;
use NITSAN\NsT3AF\Service\CredentialCipher;
use TYPO3\CMS\Core\Http\RequestFactory;

/**
 * AI Foundation adapter for ElevenLabs (text → speech + speech → text).
 *
 * Adapter type: {@see self::TYPE} (`ns_t3af.elevenlabs`)
 * Legacy type:  {@see self::LEGACY_TYPE} (`ns_t3aa.elevenlabs`) — still accepted
 * Capability:   TTS
 */
final class ElevenLabsAdapter implements AdapterInterface
{
    public const TYPE = 'ns_t3af.elevenlabs';

    /** @deprecated Kept so existing AA-era provider rows keep working. */
    public const LEGACY_TYPE = 'ns_t3aa.elevenlabs';

    public function __construct(
        private readonly CredentialCipher $cipher,
        private readonly RequestFactory $requestFactory,
    ) {}

    public static function isElevenLabsAdapterType(string $adapterType): bool
    {
        $normalized = Provider::normalizeAdapterType($adapterType);

        return $normalized === self::TYPE || $normalized === self::LEGACY_TYPE;
    }

    public function getType(): string
    {
        return self::TYPE;
    }

    public function getDisplayName(): string
    {
        return 'ElevenLabs';
    }

    public function getDefaultEndpoint(): string
    {
        return 'https://api.elevenlabs.io/v1';
    }

    /** @return list<string> */
    public function getDefaultCapabilities(): array
    {
        return [Capability::TTS];
    }

    public function testConnection(Provider $provider): VerifyResult
    {
        $start = (int) (microtime(true) * 1000);
        try {
            $apiKey = $provider->apiKeyCipher !== '' ? $this->cipher->decrypt($provider->apiKeyCipher) : '';
            $base = $provider->endpointUrl !== '' ? $provider->endpointUrl : $this->getDefaultEndpoint();
            $url = rtrim($base, '/') . '/voices';
            $response = $this->requestFactory->request($url, 'GET', [
                'headers' => [
                    'xi-api-key' => $apiKey,
                    'Accept' => 'application/json',
                ],
                'http_errors' => false,
                'timeout' => 5,
                'connect_timeout' => 5,
            ]);
            $status = $response->getStatusCode();
            $latency = (int) (microtime(true) * 1000) - $start;

            if ($status === 401) {
                // Keys can be valid for TTS/Scribe yet lack voices_read.
                if ($this->errorDetailStatus((string) $response->getBody()) === 'missing_permissions') {
                    return VerifyResult::ok(
                        'API key valid (limited scope: missing voices_read — text-to-speech still works).',
                        [],
                        $latency,
                    );
                }

                return VerifyResult::failure('Invalid API key (HTTP 401).', $latency);
            }
            if ($status >= 200 && $status < 500) {
                return VerifyResult::ok(sprintf('Endpoint reachable (HTTP %d).', $status), [], $latency);
            }

            return VerifyResult::failure(sprintf('Unexpected HTTP %d from ElevenLabs.', $status), $latency);
        } catch (\Throwable $e) {
            $latency = (int) (microtime(true) * 1000) - $start;

            return VerifyResult::failure($e->getMessage(), $latency);
        }
    }

    /**
     * Extract the ElevenLabs error discriminator (`detail.status`) from a JSON
     * error body, e.g. `invalid_api_key` vs `missing_permissions`.
     */
    private function errorDetailStatus(string $raw): string
    {
        $decoded = json_decode($raw, true);
        if (!is_array($decoded)) {
            return '';
        }
        $detail = $decoded['detail'] ?? null;

        return is_array($detail) && is_string($detail['status'] ?? null) ? $detail['status'] : '';
    }

    public function platform(Provider $provider): object
    {
        return new ElevenLabsPlatform($provider, $this->cipher, $this->requestFactory);
    }
}
