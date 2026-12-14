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

use NITSAN\NsT3AF\Api\TtsOptions;
use NITSAN\NsT3AF\Domain\Model\Provider;
use NITSAN\NsT3AF\Exception\AdapterRuntimeException;
use NITSAN\NsT3AF\Exception\CipherException;
use NITSAN\NsT3AF\Service\CredentialCipher;
use TYPO3\CMS\Core\Http\RequestFactory;

/**
 * HTTP client for ElevenLabs text-to-speech and speech-to-text (Scribe).
 *
 * Duck-typed by {@see \NITSAN\NsT3AF\Service\TtsService} via {@see speech()}.
 *
 * @internal Instantiated by {@see ElevenLabsAdapter::platform()}; not a DI service.
 */
final class ElevenLabsPlatform
{
    private const DEFAULT_ENDPOINT = 'https://api.elevenlabs.io/v1';
    private const DEFAULT_MODEL = 'eleven_multilingual_v2';
    private const DEFAULT_VOICE = 'EXAVITQu4vr4xnSDxMaL';
    private const DEFAULT_STT_MODEL = 'scribe_v1';

    public function __construct(
        private readonly Provider $provider,
        private readonly CredentialCipher $cipher,
        private readonly RequestFactory $requestFactory,
    ) {}

    /**
     * Synthesize speech from text via ElevenLabs.
     *
     * @return string Raw binary audio (mp3 by default).
     *
     * @throws AdapterRuntimeException On API error or decryption failure.
     */
    public function speech(string $modelId, string $text, TtsOptions $options): string
    {
        $text = trim($text);
        if ($text === '') {
            throw new AdapterRuntimeException('ElevenLabsPlatform: cannot synthesize empty text.');
        }

        $apiKey = $this->decryptApiKey();
        $voiceId = $options->voice !== '' ? $options->voice : self::DEFAULT_VOICE;
        $model = $modelId !== '' ? $modelId : self::DEFAULT_MODEL;

        $url = rtrim($this->endpoint(), '/') . '/text-to-speech/' . rawurlencode($voiceId);
        $body = [
            'text' => $text,
            'model_id' => $model,
            'voice_settings' => [
                'stability' => 1.0,
                'similarity_boost' => 1.0,
                'use_speaker_boost' => true,
            ],
        ];

        $response = $this->requestFactory->request($url, 'POST', [
            'headers' => [
                'Content-Type' => 'application/json',
                'Accept' => 'audio/mpeg',
                'xi-api-key' => $apiKey,
            ],
            'json' => $body,
            'http_errors' => false,
            'timeout' => 120,
            'connect_timeout' => 10,
        ]);

        $status = $response->getStatusCode();
        if ($status < 200 || $status >= 300) {
            throw new AdapterRuntimeException(
                sprintf('ElevenLabs HTTP %d: %s', $status, $this->extractError((string) $response->getBody())),
                $status,
            );
        }

        return (string) $response->getBody();
    }

    /**
     * Transcribe audio via ElevenLabs Scribe (`POST /v1/speech-to-text`).
     *
     * @throws AdapterRuntimeException On API error or decryption failure.
     */
    public function transcribe(string $audioBinary, string $filename, string $mimeType): string
    {
        if ($audioBinary === '') {
            throw new AdapterRuntimeException('ElevenLabsPlatform: cannot transcribe empty audio.');
        }

        $apiKey = $this->decryptApiKey();
        $url = rtrim($this->endpoint(), '/') . '/speech-to-text';
        $safeName = preg_replace('/[^a-zA-Z0-9._-]+/', '_', $filename) ?: 'recording.webm';
        $safeMime = $mimeType !== '' ? $mimeType : 'application/octet-stream';
        $model = $this->provider->modelId !== '' && str_starts_with($this->provider->modelId, 'scribe')
            ? $this->provider->modelId
            : self::DEFAULT_STT_MODEL;

        $response = $this->requestFactory->request($url, 'POST', [
            'headers' => [
                'xi-api-key' => $apiKey,
                'Accept' => 'application/json',
            ],
            'multipart' => [
                [
                    'name' => 'model_id',
                    'contents' => $model,
                ],
                [
                    'name' => 'file',
                    'contents' => $audioBinary,
                    'filename' => $safeName,
                    'headers' => [
                        'Content-Type' => $safeMime,
                    ],
                ],
            ],
            'http_errors' => false,
            'timeout' => 120,
            'connect_timeout' => 10,
        ]);

        $status = $response->getStatusCode();
        $raw = (string) $response->getBody();
        if ($status < 200 || $status >= 300) {
            throw new AdapterRuntimeException(
                sprintf('ElevenLabs Scribe HTTP %d: %s', $status, $this->extractError($raw)),
                $status,
            );
        }

        $decoded = json_decode($raw, true);
        $text = is_array($decoded) ? trim((string) ($decoded['text'] ?? '')) : '';
        if ($text === '') {
            throw new AdapterRuntimeException('ElevenLabs Scribe returned an empty transcript.');
        }

        return $text;
    }

    private function endpoint(): string
    {
        return $this->provider->endpointUrl !== '' ? $this->provider->endpointUrl : self::DEFAULT_ENDPOINT;
    }

    /**
     * @throws AdapterRuntimeException
     */
    private function decryptApiKey(): string
    {
        try {
            $apiKey = $this->provider->apiKeyCipher !== '' ? $this->cipher->decrypt($this->provider->apiKeyCipher) : '';
        } catch (CipherException $e) {
            throw new AdapterRuntimeException(
                sprintf('Cannot decrypt API key for provider "%s": %s', $this->provider->identifier, $e->getMessage()),
                0,
                $e,
            );
        }
        if ($apiKey === '') {
            throw new AdapterRuntimeException(
                sprintf('No API key configured for provider "%s".', $this->provider->identifier),
            );
        }

        return $apiKey;
    }

    private function extractError(string $raw): string
    {
        $decoded = json_decode($raw, true);
        if (!is_array($decoded)) {
            return $raw !== '' ? $raw : 'unknown error';
        }

        $detail = $decoded['detail'] ?? $decoded['message'] ?? null;
        if (is_array($detail)) {
            $detail = $detail['message'] ?? json_encode($detail);
        }

        return is_string($detail) && $detail !== '' ? $detail : $raw;
    }
}
