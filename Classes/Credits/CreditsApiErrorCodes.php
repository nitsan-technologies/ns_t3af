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

namespace NITSAN\NsT3AF\Credits;

/**
 * T3Planet Credits API error codes (mirrors server AiErrorCodes).
 *
 * @internal
 */
final class CreditsApiErrorCodes
{
    public const TOKEN_MISSING = 'token_missing';
    public const TOKEN_INVALID = 'token_invalid';
    public const TOKEN_IP_MISMATCH = 'token_ip_mismatch';
    public const TOKEN_REFRESH_NOT_ALLOWED = 'token_refresh_not_allowed';
    public const TOKEN_IP_CONFLICT = 'token_ip_conflict';
    /**
     * This server's IP already belongs to a paying customer's account (shared hosting).
     *
     * Distinct from TOKEN_IP_CONFLICT because the response differs: a plain conflict means
     * "drop your bearer and adopt this IP's account", which must never happen here — adopting
     * would hand this install someone else's paid credits. Keep the stored bearer and point the
     * admin at claim-code recovery instead.
     */
    public const TOKEN_IP_PAID_CONFLICT = 'token_ip_paid_conflict';
    public const LICENSE_INVALID = 'license_invalid';
    public const LICENSE_EXPIRED = 'license_expired';
    public const LICENSE_SUSPENDED = 'license_suspended';
    public const DOMAIN_MISMATCH = 'domain_mismatch';
    public const INSUFFICIENT_CREDITS = 'insufficient_credits';
    public const PLAN_EXPIRED = 'plan_expired';
    public const RATE_LIMITED = 'rate_limited';
    public const IDEMPOTENCY_CONFLICT = 'idempotency_conflict';
    public const CHARGE_IN_PROGRESS = 'charge_in_progress';
    public const STREAM_IN_PROGRESS = 'stream_in_progress';
    public const FEATURE_UNKNOWN = 'feature_unknown';
    public const REQUEST_NOT_FOUND = 'request_not_found';
    public const ADMIN_UNAUTHORIZED = 'admin_unauthorized';
    public const UPSTREAM_AI_ERROR = 'upstream_ai_error';
    public const UPSTREAM_AI_TIMEOUT = 'upstream_ai_timeout';
    public const REQUIRED_FIELD_MISSING = 'required_field_missing';
    public const METHOD_NOT_ALLOWED = 'method_not_allowed';
    public const INTERNAL_ERROR = 'internal_error';
    public const DAILY_CAP_EXCEEDED = 'daily_cap_exceeded';
    public const CONCURRENCY_LIMIT = 'concurrency_limit';
    public const USAGE_ANOMALY = 'usage_anomaly';
    public const BATCH_INVALID = 'batch_invalid';
    public const MODEL_UNKNOWN = 'model_unknown';
    public const MODEL_NOT_ALLOWED = 'model_not_allowed';
    public const TOOLS_UNSUPPORTED = 'tools_unsupported';
    public const REQUEST_TOO_LARGE = 'request_too_large';
    public const UNSUPPORTED_CONTENT = 'unsupported_content';
    public const CONTEXT_LENGTH_EXCEEDED = 'context_length_exceeded';

    /** Client-side codes (not emitted by remote API). */
    public const NETWORK_ERROR = 'network_error';
    /** The HTTP client timed out waiting for T3Planet Credits (distinct from a reachability failure). */
    public const CLIENT_TIMEOUT = 'client_timeout';
    public const INVALID_RESPONSE = 'invalid_response';
    public const LICENSE_KEYS_MISSING = 'license_keys_missing';
    public const NO_LICENSES = 'no_licenses';
    public const FEATURE_KEY_REQUIRED = 'feature_key_required';
    public const CONTACT_REQUIRED = 'contact_required';
    public const API_ERROR = 'api_error';
    /** Idempotent replay of a request whose stored content was removed under the retention policy. */
    public const CONTENT_REMOVED = 'content_removed';

    public static function httpStatus(string $code, int $responseStatus = 0): int
    {
        if ($responseStatus >= 400) {
            return $responseStatus;
        }

        return match ($code) {
            self::TOKEN_MISSING, self::TOKEN_INVALID, self::ADMIN_UNAUTHORIZED => 401,
            self::TOKEN_IP_MISMATCH, self::TOKEN_REFRESH_NOT_ALLOWED, self::TOKEN_IP_CONFLICT, self::TOKEN_IP_PAID_CONFLICT, self::LICENSE_INVALID, self::LICENSE_EXPIRED, self::LICENSE_SUSPENDED, self::DOMAIN_MISMATCH, self::MODEL_NOT_ALLOWED => 403,
            self::INSUFFICIENT_CREDITS, self::PLAN_EXPIRED, self::DAILY_CAP_EXCEEDED => 402,
            self::RATE_LIMITED, self::CONCURRENCY_LIMIT, self::USAGE_ANOMALY => 429,
            self::IDEMPOTENCY_CONFLICT, self::CHARGE_IN_PROGRESS, self::STREAM_IN_PROGRESS => 409,
            self::REQUEST_TOO_LARGE => 413,
            self::FEATURE_UNKNOWN, self::REQUIRED_FIELD_MISSING, self::REQUEST_NOT_FOUND, self::MODEL_UNKNOWN, self::TOOLS_UNSUPPORTED, self::UNSUPPORTED_CONTENT, self::CONTEXT_LENGTH_EXCEEDED => 422,
            self::UPSTREAM_AI_ERROR, self::UPSTREAM_AI_TIMEOUT => 502,
            self::METHOD_NOT_ALLOWED => 405,
            self::CONTENT_REMOVED => 410,
            self::LICENSE_KEYS_MISSING, self::NO_LICENSES, self::FEATURE_KEY_REQUIRED, self::CONTACT_REQUIRED, self::BATCH_INVALID, 'invalid_claim_code', 'claim_code_expired', 'claim_code_used' => 400,
            self::CLIENT_TIMEOUT => 504,
            self::NETWORK_ERROR, self::INVALID_RESPONSE, self::API_ERROR => 502,
            default => 500,
        };
    }
}
