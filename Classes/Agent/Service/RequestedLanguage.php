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
 * A language the editor names that the site does not have ("Japanese", "Klingon").
 *
 * With one target language a model fills in that language for any name it is given, and the card then shows
 * "German" for a request in Japanese. The editor has to be told instead.
 *
 * @internal
 */
final class RequestedLanguage
{
    /** Tools whose language argument comes from a language the editor names. */
    private const LANGUAGE_TOOLS = [
        't3ai_glossary_save',
        't3ai_translate_page',
        't3ai_translate_content',
        't3ai_translate_news',
        't3ai_record_translate',
        't3ai_mass_translation_queue_add',
    ];

    /** A queue request that the model turned into a removal; the language check still applies. */
    public static function isQueueAddRequestForRemoval(string $toolName, string $request): bool
    {
        return strtolower(trim($toolName)) === 't3ai_mass_translation_queue_remove'
            && preg_match('/\b(queue|add|enqueue|translate|translation|übersetz\w*|warteschlange)\b/iu', $request) === 1
            && preg_match('/\b(remove|delete|clear|drop|entfern\w*|lösch\w*)\b/iu', $request) !== 1;
    }

    /**
     * Alias groups (English and German names, ISO code). The first entry is the English name.
     *
     * @var list<list<string>>
     */
    private const LANGUAGES = [
        ['English', 'Englisch'],
        ['German', 'Deutsch'],
        ['French', 'Französisch', 'Francais', 'Français'],
        ['Spanish', 'Spanisch', 'Español', 'Espanol'],
        ['Italian', 'Italienisch', 'Italiano'],
        ['Portuguese', 'Portugiesisch', 'Português'],
        ['Dutch', 'Niederländisch', 'Nederlands'],
        ['Polish', 'Polnisch', 'Polski'],
        ['Russian', 'Russisch'],
        ['Ukrainian', 'Ukrainisch'],
        ['Czech', 'Tschechisch'],
        ['Slovak', 'Slowakisch'],
        ['Hungarian', 'Ungarisch'],
        ['Romanian', 'Rumänisch'],
        ['Bulgarian', 'Bulgarisch'],
        ['Greek', 'Griechisch'],
        ['Turkish', 'Türkisch'],
        ['Swedish', 'Schwedisch'],
        ['Danish', 'Dänisch'],
        ['Norwegian', 'Norwegisch'],
        ['Finnish', 'Finnisch'],
        ['Japanese', 'Japanisch'],
        ['Chinese', 'Chinesisch', 'Mandarin'],
        ['Korean', 'Koreanisch'],
        ['Arabic', 'Arabisch'],
        ['Hebrew', 'Hebräisch'],
        ['Hindi'],
        ['Thai'],
        ['Vietnamese', 'Vietnamesisch'],
        ['Indonesian', 'Indonesisch'],
        ['Latin', 'Latein'],
        ['Klingon', 'Klingonisch'],
    ];

    /** ISO 639-1 → English language name. Used for locale/iso, not for scanning the request. */
    private const ISO = [
        'en' => 'English',
        'de' => 'German',
        'fr' => 'French',
        'es' => 'Spanish',
        'it' => 'Italian',
        'pt' => 'Portuguese',
        'nl' => 'Dutch',
        'pl' => 'Polish',
        'ru' => 'Russian',
        'uk' => 'Ukrainian',
        'cs' => 'Czech',
        'sk' => 'Slovak',
        'hu' => 'Hungarian',
        'ro' => 'Romanian',
        'bg' => 'Bulgarian',
        'el' => 'Greek',
        'tr' => 'Turkish',
        'sv' => 'Swedish',
        'da' => 'Danish',
        'no' => 'Norwegian',
        'fi' => 'Finnish',
        'ja' => 'Japanese',
        'zh' => 'Chinese',
        'ko' => 'Korean',
        'ar' => 'Arabic',
        'he' => 'Hebrew',
        'hi' => 'Hindi',
        'th' => 'Thai',
        'vi' => 'Vietnamese',
        'id' => 'Indonesian',
        'la' => 'Latin',
    ];

    public static function isLanguageTool(string $toolName): bool
    {
        return in_array(strtolower(trim($toolName)), self::LANGUAGE_TOOLS, true);
    }

    /**
     * First language name the editor wrote ("in German" → German). Quoted text is ignored.
     */
    public static function namedIn(string $request): string
    {
        $text = (string) preg_replace('/(["“”„\'‚‘’«»]).{0,200}?\1/u', ' ', $request);
        $text = (string) preg_replace('/[“„«][^”“»]{0,200}[”“»]/u', ' ', $text);
        foreach (self::LANGUAGES as $aliases) {
            foreach ($aliases as $alias) {
                if (preg_match(self::aliasPattern($alias), $text) === 1) {
                    return $aliases[0];
                }
            }
        }

        return '';
    }

    /**
     * The first named language the site does not have, or null. Only a request that names no site language
     * counts: "French fries in German" is about German.
     *
     * @param list<array<string, mixed>> $siteLanguages entries with title and optional locale/iso
     */
    public static function unavailable(string $request, array $siteLanguages): ?string
    {
        $available = [];
        foreach ($siteLanguages as $language) {
            foreach (self::identities($language) as $identity) {
                $available[$identity] = true;
            }
        }
        if ($available === []) {
            return null;
        }

        // Quoted text is the term or the content, not a language to pick.
        $text = (string) preg_replace('/(["“”„\'‚‘’«»]).{0,200}?\1/u', ' ', $request);
        $text = (string) preg_replace('/[“„«][^”“»]{0,200}[”“»]/u', ' ', $text);

        $missing = null;
        $namedAvailable = [];
        $namedMissing = [];
        foreach (self::LANGUAGES as $aliases) {
            foreach ($aliases as $alias) {
                if (preg_match(self::aliasPattern($alias), $text) !== 1) {
                    continue;
                }
                if (isset($available[self::canonical($aliases[0])])) {
                    $namedAvailable[] = $alias;
                } else {
                    $namedMissing[] = $alias;
                    $missing ??= $aliases[0];
                }
                break;
            }
        }
        if ($namedAvailable === []) {
            return $missing;
        }

        // "German and Spanish": a language listed next to a site language is a target too, not a stray word.
        foreach ($namedMissing as $gone) {
            foreach ($namedAvailable as $kept) {
                $a = self::aliasBody($gone);
                $b = self::aliasBody($kept);
                $join = '\s*(?:,|&|\/|and|und|or|oder|plus|sowie)?\s*';
                if (preg_match('/(?<![\p{L}\p{N}_])' . $a . '(?:e[nrsm]?)?' . $join . $b . '(?![\p{L}\p{N}_])/iu', $text) === 1
                    || preg_match('/(?<![\p{L}\p{N}_])' . $b . '(?:e[nrsm]?)?' . $join . $a . '(?:e[nrsm]?)?(?![\p{L}\p{N}_])/iu', $text) === 1) {
                    foreach (self::LANGUAGES as $aliases) {
                        if (in_array($gone, $aliases, true)) {
                            return $aliases[0];
                        }
                    }
                }
            }
        }

        return null;
    }

    /**
     * True when the text is the name of a language the site does not have ("Spanish" as a button label).
     *
     * @param list<array<string, mixed>> $siteLanguages
     */
    public static function isUnavailableName(string $name, array $siteLanguages): bool
    {
        $needle = mb_strtolower(trim($name));
        if ($needle === '' || $siteLanguages === []) {
            return false;
        }
        foreach ($siteLanguages as $language) {
            if (mb_strtolower(trim((string) ($language['title'] ?? ''))) === $needle) {
                return false;
            }
        }
        foreach (self::LANGUAGES as $aliases) {
            foreach ($aliases as $alias) {
                if (mb_strtolower($alias) === $needle) {
                    return !self::siteHas($aliases[0], $siteLanguages);
                }
            }
        }

        return false;
    }

    /**
     * True when a site language is this language by title, ISO, locale, or navigation title.
     *
     * @param array<string, mixed> $language
     */
    public static function languageHas(array $language, string $languageName): bool
    {
        return in_array(self::canonical($languageName), self::identities($language), true);
    }

    /**
     * True when the request names this site-language title as its own word.
     * Two-letter titles stay case-sensitive so "at" is not AT and "English" is not EN.
     */
    public static function titleInRequest(string $request, string $title): bool
    {
        $title = trim($title);
        if ($title === '' || trim($request) === '') {
            return false;
        }
        if (mb_strlen($title) <= 2) {
            return preg_match('/(?<![\p{L}\p{N}_])' . preg_quote($title, '/') . '(?![\p{L}\p{N}_])/u', $request) === 1;
        }

        return preg_match('/(?<![\p{L}\p{N}_])' . preg_quote($title, '/') . '(?![\p{L}\p{N}_])/iu', $request) === 1;
    }

    /**
     * Site languages the request points at. One named title wins over a language that fits several regions.
     *
     * @param list<array<string, mixed>> $siteLanguages
     * @return list<array<string, mixed>>
     */
    public static function selected(string $request, array $siteLanguages): array
    {
        $titleHits = [];
        foreach ($siteLanguages as $language) {
            if (self::titleInRequest($request, (string) ($language['title'] ?? ''))) {
                $titleHits[] = $language;
            }
        }
        if (count($titleHits) === 1) {
            return $titleHits;
        }

        $named = [];
        $text = (string) preg_replace('/(["“”„\'‚‘’«»]).{0,200}?\1/u', ' ', $request);
        $text = (string) preg_replace('/[“„«][^”“»]{0,200}[”“»]/u', ' ', $text);
        foreach (self::LANGUAGES as $aliases) {
            foreach ($aliases as $alias) {
                if (preg_match(self::aliasPattern($alias), $text) === 1) {
                    $named[] = $aliases[0];
                    break;
                }
            }
        }

        $hits = [];
        foreach ($siteLanguages as $index => $language) {
            $id = (int) ($language['id'] ?? $index);
            $keep = false;
            foreach ($titleHits as $titleHit) {
                if ($titleHit === $language) {
                    $keep = true;
                    break;
                }
            }
            foreach ($named as $languageName) {
                if (self::languageHas($language, $languageName)) {
                    $keep = true;
                    break;
                }
            }
            if ($keep) {
                $hits[$id] = $language;
            }
        }

        return array_values($hits);
    }

    /**
     * @param list<array<string, mixed>> $siteLanguages
     */
    public static function siteHas(string $languageName, array $siteLanguages): bool
    {
        foreach ($siteLanguages as $language) {
            if (self::languageHas($language, $languageName)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Canonical language keys this site language can stand for.
     *
     * @param array<string, mixed> $language
     * @return list<string>
     */
    public static function identities(array $language): array
    {
        $found = [];
        foreach (['title', 'navigationTitle'] as $key) {
            $raw = trim((string) ($language[$key] ?? ''));
            if ($raw === '') {
                continue;
            }
            $found[self::canonical($raw)] = true;
            $fromTitleIso = self::canonicalFromIsoTitle($raw);
            if ($fromTitleIso !== '') {
                $found[$fromTitleIso] = true;
            }
            $named = self::namedIn($raw);
            if ($named !== '') {
                $found[self::canonical($named)] = true;
            }
        }
        foreach (['iso', 'locale', 'hreflang'] as $key) {
            $code = self::languageCode((string) ($language[$key] ?? ''));
            if ($code !== '' && isset(self::ISO[$code])) {
                $found[self::canonical(self::ISO[$code])] = true;
            }
        }

        return array_keys($found);
    }

    private static function aliasBody(string $alias): string
    {
        return preg_quote($alias, '/');
    }

    private static function aliasPattern(string $alias): string
    {
        return '/(?<![\p{L}\p{N}_])' . preg_quote($alias, '/') . '(?:e[nrsm]?)?(?![\p{L}\p{N}_])/iu';
    }

    /**
     * @param list<array<string, mixed>> $siteLanguages
     */
    public static function titles(array $siteLanguages): string
    {
        $titles = [];
        foreach ($siteLanguages as $language) {
            $title = trim((string) ($language['title'] ?? ''));
            if ($title !== '') {
                $titles[] = $title;
            }
        }

        return implode(', ', array_values(array_unique($titles)));
    }

    private static function canonical(string $name): string
    {
        $needle = mb_strtolower(trim($name));
        foreach (self::LANGUAGES as $aliases) {
            foreach ($aliases as $alias) {
                if (mb_strtolower($alias) === $needle) {
                    return mb_strtolower($aliases[0]);
                }
            }
        }

        return $needle;
    }

    /**
     * Two-letter site titles such as EN/DE/FR. UK is a region title, not Ukrainian.
     */
    private static function canonicalFromIsoTitle(string $title): string
    {
        $needle = mb_strtolower(trim($title));
        if ($needle === 'uk' || !isset(self::ISO[$needle])) {
            return '';
        }

        return mb_strtolower(self::ISO[$needle]);
    }

    private static function languageCode(string $value): string
    {
        $normalized = strtolower(str_replace('_', '-', trim($value)));
        $normalized = (string) preg_replace('/\..*$/', '', $normalized);
        $part = explode('-', $normalized)[0] ?? '';

        return preg_match('/^[a-z]{2,3}$/', $part) === 1 ? $part : '';
    }
}
