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
 * Blog and page suggestion cards store the article JSON for Apply and show the readable draft.
 * A Custom edit that is not that JSON falls back to the draft.
 *
 * @internal
 */
final class AgentArticlePreview
{
    /**
     * @return array{payload: string, fellBackToDraft: bool}
     */
    public static function resolveEdit(string $edit, string $draftJson): array
    {
        $edit = trim($edit);
        if ($edit !== '' && self::isArticleJson($edit)) {
            return ['payload' => $edit, 'fellBackToDraft' => false];
        }

        return ['payload' => $draftJson, 'fellBackToDraft' => true];
    }

    public static function format(string $json): string
    {
        $article = self::decode($json);
        if ($article === null) {
            return $json;
        }

        $lines = [trim((string) $article['title'])];
        $intro = trim((string) ($article['intro'] ?? ''));
        if ($intro !== '') {
            $lines[] = '';
            $lines[] = 'Intro';
            $lines[] = $intro;
        }
        foreach (is_array($article['sections'] ?? null) ? $article['sections'] : [] as $section) {
            if (!is_array($section)) {
                continue;
            }
            $heading = trim((string) ($section['heading'] ?? ''));
            if ($heading !== '') {
                $lines[] = '';
                $lines[] = $heading;
            }
            $lead = trim((string) ($section['lead'] ?? ''));
            if ($lead !== '') {
                $lines[] = $lead;
            }
            foreach (is_array($section['paragraphs'] ?? null) ? $section['paragraphs'] : [] as $paragraph) {
                $text = trim((string) $paragraph);
                if ($text !== '') {
                    $lines[] = $text;
                }
            }
            $list = is_array($section['list'] ?? null) ? $section['list'] : [];
            foreach (is_array($list['items'] ?? null) ? $list['items'] : [] as $item) {
                $text = trim((string) $item);
                if ($text !== '') {
                    $lines[] = '- ' . $text;
                }
            }
            $table = is_array($section['table'] ?? null) ? $section['table'] : [];
            $headers = [];
            foreach (is_array($table['headers'] ?? null) ? $table['headers'] : [] as $header) {
                $text = trim((string) $header);
                if ($text !== '') {
                    $headers[] = $text;
                }
            }
            if ($headers !== []) {
                $lines[] = implode(' | ', $headers);
            }
            foreach (is_array($table['rows'] ?? null) ? $table['rows'] : [] as $row) {
                $cells = is_array($row) && isset($row['cells']) && is_array($row['cells']) ? $row['cells'] : (is_array($row) ? $row : []);
                $texts = [];
                foreach ($cells as $cell) {
                    $text = trim((string) $cell);
                    if ($text !== '') {
                        $texts[] = $text;
                    }
                }
                if ($texts !== []) {
                    $lines[] = implode(' | ', $texts);
                }
            }
        }
        $sourceLines = [];
        foreach (is_array($article['sources'] ?? null) ? $article['sources'] : [] as $source) {
            if (!is_array($source)) {
                continue;
            }
            $label = trim((string) ($source['label'] ?? ''));
            $url = trim((string) ($source['url'] ?? ''));
            if ($label !== '' || $url !== '') {
                $sourceLines[] = implode(' — ', array_values(array_filter([$label, $url], static fn(string $part): bool => $part !== '')));
            }
        }
        if ($sourceLines !== []) {
            $lines[] = '';
            $lines[] = 'Sources';
            foreach ($sourceLines as $sourceLine) {
                $lines[] = $sourceLine;
            }
        }

        return implode("\n", $lines);
    }

    public static function isArticleJson(string $value): bool
    {
        return self::decode($value) !== null;
    }

    /**
     * @return array<string, mixed>|null
     */
    private static function decode(string $json): ?array
    {
        try {
            $decoded = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return null;
        }
        if (!is_array($decoded) || trim((string) ($decoded['title'] ?? '')) === '' || !is_array($decoded['sections'] ?? null) || $decoded['sections'] === []) {
            return null;
        }

        return $decoded;
    }
}
