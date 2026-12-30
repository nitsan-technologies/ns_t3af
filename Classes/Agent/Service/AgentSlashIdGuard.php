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

namespace NITSAN\NsT3AF\Agent\Service;

/**
 * Checks the ID arguments of a typed slash command before defaults are filled in.
 *
 * JSON and named arguments arrive as written, and the tool invocation casts them to int:
 * "1 OR 1=1" becomes 1, and an explicit 0 is treated as "not given" and replaced by the
 * current page's record. Both read a record the editor did not name, so they are refused.
 * Only rootPageId 0 keeps its meaning "the current site".
 *
 * @internal
 */
final class AgentSlashIdGuard
{
    public const MESSAGE = 'That id is not valid. Use a positive number.';

    public const LIMIT_MESSAGE = 'That limit is not valid. Use a whole number.';

    private const ID_PARAM_NAMES = [
        'uid',
        'chatbotUid',
        'pageId',
        'pid',
        'rootPageId',
        'dataId',
        'workspaceVersionUid',
        'parentPageId',
        'target',
        'fileUid',
    ];

    /**
     * @param array<string, mixed> $arguments
     *
     * @throws \InvalidArgumentException when an ID argument is not a positive whole number
     */
    public static function assertValidIds(array $arguments): void
    {
        foreach (self::ID_PARAM_NAMES as $name) {
            if (!array_key_exists($name, $arguments)) {
                continue;
            }
            $value = $arguments[$name];
            if ($value === null || $value === '') {
                continue;
            }
            if ($name === 'rootPageId' && self::isZero($value)) {
                // rootPageId 0 means "the current site".
                continue;
            }
            if (!self::isPositiveWholeNumber($value)) {
                throw new \InvalidArgumentException(self::MESSAGE);
            }
        }
        // 0 and negative limits are clamped to 1 by the tools; only text such as "ten" is refused.
        $limit = $arguments['limit'] ?? null;
        if ($limit !== null && $limit !== '' && !is_int($limit) && !(is_string($limit) && preg_match('/^\s*-?\d+\s*$/', $limit) === 1)) {
            throw new \InvalidArgumentException(self::LIMIT_MESSAGE);
        }
    }

    private static function isZero(mixed $value): bool
    {
        return $value === 0 || (is_string($value) && trim($value) === '0');
    }

    private static function isPositiveWholeNumber(mixed $value): bool
    {
        if (is_int($value)) {
            return $value >= 1;
        }
        if (is_float($value)) {
            return $value >= 1.0 && floor($value) === $value;
        }
        if (is_string($value)) {
            $value = trim($value);

            return preg_match('/^\d+$/', $value) === 1 && (int) $value >= 1;
        }

        return false;
    }
}
