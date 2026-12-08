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

namespace NITSAN\NsT3AF\Credits\Service;

use NITSAN\NsT3AF\Credits\CreditsApiErrorCodes;
use NITSAN\NsT3AF\Credits\Exception\CreditsApiException;
use NITSAN\NsT3AF\Credits\Exception\InsufficientCreditsException;

/**
 * Maps T3Planet Credits API error codes to backend user-facing messages.
 *
 * @internal
 */
final class CreditsApiErrorMessageResolver
{
    private const LANGUAGE_FILE = 'LLL:EXT:ns_t3af/Resources/Private/Language/locallang_credits.xlf:';

    public function resolve(CreditsApiException $exception): string
    {
        $message = $this->translate($exception->errorCode, $exception);
        if ($message !== '') {
            return $message;
        }

        return $this->translate('api_error', $exception)
            ?: 'The T3Planet Credits service returned an unexpected error. Please try again later.';
    }

    /**
     * @return array<string, mixed>
     */
    public function buildErrorPayload(CreditsApiException $exception): array
    {
        $userMessage = $this->resolve($exception);
        $payload = [
            'status' => false,
            'error_code' => $exception->errorCode,
            'error' => $exception->errorCode,
            'message' => $userMessage,
            'userMessage' => $userMessage,
        ];

        if ($exception instanceof InsufficientCreditsException && $exception->topupUrl !== '') {
            $payload['topup_url'] = $exception->topupUrl;
        }

        foreach ($exception->extra as $key => $value) {
            $payload[$key] = $value;
        }

        if (
            $exception->errorCode === CreditsApiErrorCodes::TOKEN_IP_MISMATCH
            && !array_key_exists('ip_lock_enforced', $payload)
        ) {
            $payload['ip_lock_enforced'] = true;
        }

        return $payload;
    }

    private function translate(string $errorCode, CreditsApiException $exception): string
    {
        $label = (string) (($GLOBALS['LANG'] ?? null)?->sL(self::LANGUAGE_FILE . 'credits.api.error.' . $errorCode) ?? '');
        if ($label === '' || $label === 'credits.api.error.' . $errorCode) {
            return '';
        }

        return match ($errorCode) {
            'rate_limited' => sprintf(
                $label,
                $this->formatRetryAfter(max(1, (int) ($exception->extra['retry_after'] ?? 60))),
            ),
            'insufficient_credits' => $this->appendTopupHint($label, $exception),
            default => $this->fillPlaceholders($label, $exception),
        };
    }

    /**
     * Fills {model} / {param} (and other scalar extras) in translated labels.
     */
    private function fillPlaceholders(string $label, CreditsApiException $exception): string
    {
        if (!str_contains($label, '{')) {
            return $label;
        }

        $replace = [];
        foreach (['model', 'param'] as $key) {
            $value = $exception->extra[$key] ?? '';
            $replace['{' . $key . '}'] = is_scalar($value) && (string) $value !== '' ? (string) $value : '?';
        }

        return strtr($label, $replace);
    }

    private function formatRetryAfter(int $seconds): string
    {
        if ($seconds < 60) {
            return sprintf('%d seconds', $seconds);
        }

        if ($seconds < 3600) {
            $minutes = (int) round($seconds / 60);

            return $minutes === 1 ? '1 minute' : sprintf('%d minutes', $minutes);
        }

        $hours = (int) round($seconds / 3600);

        return $hours === 1 ? '1 hour' : sprintf('%d hours', $hours);
    }

    private function appendTopupHint(string $label, CreditsApiException $exception): string
    {
        if (!$exception instanceof InsufficientCreditsException || $exception->topupUrl === '') {
            return $label;
        }

        $hint = (string) (($GLOBALS['LANG'] ?? null)?->sL(self::LANGUAGE_FILE . 'credits.api.error.insufficient_credits.topup_hint') ?? '');
        if ($hint === '' || $hint === 'credits.api.error.insufficient_credits.topup_hint') {
            return $label . ' ' . $exception->topupUrl;
        }

        return $label . ' ' . sprintf($hint, $exception->topupUrl);
    }
}
