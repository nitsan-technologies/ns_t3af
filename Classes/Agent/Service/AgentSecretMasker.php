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
 * Hides passwords and similar secrets that an editor typed into the AI Agent or that a tool takes
 * (for example `solrPassword` inside the `settingsJson` of the search settings).
 *
 * Used for the confirmation card, the answer sent to the browser and the stored conversation, so a
 * later question like "what did I set?" cannot read the secret back from the history.
 *
 * @internal
 */
final class AgentSecretMasker
{
    public const MASK = '••••••';

    /** Names of a field that holds a secret (case-insensitive; camelCase and snake_case both match). */
    private const SECRET_NAME = '[A-Za-z0-9_-]*(?:password|passwd|passphrase|secret|api[_-]?key|(?:access|auth|refresh|bearer)[_-]?token|private[_-]?key)[A-Za-z0-9_-]*';

    /** A secret given as a JSON pair, also inside a JSON string: solrPassword\": \"value\". */
    private const JSON_PAIR = '/(\b' . self::SECRET_NAME . '\b\\\\*"?\s*:\s*\\\\*")([^"]*?)(\\\\*")/iu';

    /** "password is Abc123", "password = Abc123", "password to Abc123" in text typed by the editor. */
    private const PLAIN_PAIR = '/(\b(?:password|passwort|passwd|kennwort|passphrase)\b\s*(?:=|:|\bis\b|\bist\b|\bto\b|\bauf\b)\s*[\'"“„]?)((?=[^\s\'"”“„,;]*[\d!@#$%^&*_+=?~-])[^\s\'"”“„,;]{3,})/iu';

    private const MIN_LENGTH_TO_HIDE_EVERYWHERE = 6;

    /**
     * @param bool $typedByEditor also hide "password is X" written as a sentence
     */
    public static function mask(string $text, bool $typedByEditor = false): string
    {
        if ($text === '') {
            return $text;
        }
        $masked = (string) preg_replace_callback(
            self::JSON_PAIR,
            static fn(array $m): string => self::alreadyMasked($m[2]) ? $m[0] : $m[1] . self::MASK . $m[3],
            $text,
        );
        if ($typedByEditor) {
            $masked = (string) preg_replace_callback(
                self::PLAIN_PAIR,
                static fn(array $m): string => self::alreadyMasked($m[2]) ? $m[0] : $m[1] . self::MASK,
                $masked,
            );
        }

        return $masked;
    }

    /**
     * Value of a field that is a secret by its name: shown as a mask. Other values are scanned for secret pairs.
     */
    public static function maskValue(string $key, string $value): string
    {
        if ($value === '') {
            return $value;
        }
        if (preg_match('/^' . self::SECRET_NAME . '$/iu', $key) === 1) {
            return self::MASK;
        }

        return self::mask($value);
    }

    /**
     * Messages of a conversation (or a reply): secrets are hidden in place, and a secret that was typed or
     * sent as a JSON value is also hidden wherever else it is repeated, for example in the assistant's answer.
     *
     * @param list<array<string, mixed>> $messages
     * @param list<string> $knownSecrets secrets seen earlier in the same conversation
     * @return list<array<string, mixed>>
     */
    public static function maskMessages(array $messages, array $knownSecrets = []): array
    {
        $secrets = $knownSecrets;
        foreach ($messages as $message) {
            if (is_array($message)) {
                array_push($secrets, ...self::secretsIn($message, ($message['role'] ?? '') === 'user'));
            }
        }
        $secrets = self::longestFirst($secrets);

        $masked = [];
        foreach ($messages as $message) {
            $masked[] = is_array($message)
                ? self::maskNode($message, ($message['role'] ?? '') === 'user', $secrets)
                : $message;
        }

        return $masked;
    }

    /**
     * The answer sent to the browser: secrets of the whole conversation are hidden in it.
     *
     * @param list<array<string, mixed>> $reply
     * @param list<array<string, mixed>> $conversation messages of the conversation including this turn's question
     * @return list<array<string, mixed>>
     */
    public static function maskReply(array $reply, array $conversation): array
    {
        $known = [];
        foreach ($conversation as $message) {
            if (is_array($message)) {
                array_push($known, ...self::secretsIn($message, ($message['role'] ?? '') === 'user'));
            }
        }

        return self::maskMessages($reply, $known);
    }

    /**
     * @param array<string, mixed> $node
     * @return list<string>
     */
    public static function secretsIn(array $node, bool $typedByEditor): array
    {
        $found = [];
        foreach ($node as $item) {
            if (is_string($item)) {
                foreach (self::secretValues($item, $typedByEditor) as $value) {
                    $found[] = $value;
                }
            } elseif (is_array($item)) {
                array_push($found, ...self::secretsIn($item, $typedByEditor));
            }
        }

        return array_values(array_unique($found));
    }

    /**
     * @return list<string>
     */
    private static function secretValues(string $text, bool $typedByEditor): array
    {
        $values = [];
        if (preg_match_all(self::JSON_PAIR, $text, $matches) > 0) {
            foreach ($matches[2] as $value) {
                if (!self::alreadyMasked($value) && mb_strlen($value) >= self::MIN_LENGTH_TO_HIDE_EVERYWHERE) {
                    $values[] = $value;
                }
            }
        }
        if ($typedByEditor && preg_match_all(self::PLAIN_PAIR, $text, $matches) > 0) {
            foreach ($matches[2] as $value) {
                if (!self::alreadyMasked($value) && mb_strlen($value) >= self::MIN_LENGTH_TO_HIDE_EVERYWHERE) {
                    $values[] = $value;
                }
            }
        }

        return $values;
    }

    /**
     * @param array<string, mixed> $node
     * @param list<string> $secrets
     * @return array<string, mixed>
     */
    private static function maskNode(array $node, bool $typedByEditor, array $secrets): array
    {
        // A card row {"key": "solrPassword", "value": "…"}: the key says it is a secret.
        $rowKey = is_string($node['key'] ?? null) ? $node['key'] : null;

        $out = [];
        foreach ($node as $name => $item) {
            if (is_string($item)) {
                $text = $rowKey !== null && $name === 'value'
                    ? self::maskValue($rowKey, $item)
                    : self::mask($item, $typedByEditor);
                $out[$name] = $secrets === [] ? $text : str_replace($secrets, self::MASK, $text);
            } elseif (is_array($item)) {
                $out[$name] = self::maskNode($item, $typedByEditor, $secrets);
            } else {
                $out[$name] = $item;
            }
        }

        return $out;
    }

    private static function alreadyMasked(string $value): bool
    {
        return $value === '' || str_contains($value, self::MASK) || in_array($value, ['***', '…'], true);
    }

    /**
     * @param list<string> $secrets
     * @return list<string>
     */
    private static function longestFirst(array $secrets): array
    {
        $secrets = array_values(array_unique(array_filter($secrets, static fn(string $s): bool => $s !== '')));
        usort($secrets, static fn(string $a, string $b): int => mb_strlen($b) <=> mb_strlen($a));

        return $secrets;
    }
}
