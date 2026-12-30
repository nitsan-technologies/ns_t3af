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

namespace NITSAN\NsT3AF\Mcp\Support;

/**
 * MCP / slash arguments arrive as strings. PHP's (int) cast turns "1 OR 1=1" into 1 and "ten" into 0.
 * Tools that take ids must refuse those before acting on the wrong record.
 */
final class McpStrictInt
{
    /**
     * @throws \InvalidArgumentException
     */
    public static function requirePositive(mixed $raw, string $parameterName): int
    {
        if (is_int($raw)) {
            if ($raw <= 0) {
                throw new \InvalidArgumentException(
                    'Parameter ' . $parameterName . ' must be a positive whole number.',
                );
            }

            return $raw;
        }
        if (is_string($raw)) {
            $raw = trim($raw);
            if ($raw !== '' && preg_match('/^\d+$/', $raw) === 1) {
                $value = (int) $raw;
                if ($value > 0) {
                    return $value;
                }
            }
        }

        throw new \InvalidArgumentException(
            'Parameter ' . $parameterName . ' must be a positive whole number.',
        );
    }

    /**
     * Optional limit: omit / null / '' keep $default. A given value must be digits only, then clamped.
     *
     * @throws \InvalidArgumentException
     */
    public static function requireLimit(mixed $raw, int $default = 100, int $min = 1, int $max = 500): int
    {
        if ($raw === null || $raw === '') {
            return $default;
        }
        if (is_int($raw)) {
            if ($raw < $min || $raw > $max) {
                throw new \InvalidArgumentException(
                    'Parameter limit must be a whole number from ' . $min . ' to ' . $max . '.',
                );
            }

            return $raw;
        }
        if (is_string($raw)) {
            $raw = trim($raw);
            if ($raw !== '' && preg_match('/^\d+$/', $raw) === 1) {
                $value = (int) $raw;
                if ($value >= $min && $value <= $max) {
                    return $value;
                }
                throw new \InvalidArgumentException(
                    'Parameter limit must be a whole number from ' . $min . ' to ' . $max . '.',
                );
            }
        }

        throw new \InvalidArgumentException(
            'Parameter limit must be a whole number from ' . $min . ' to ' . $max . '.',
        );
    }
}
