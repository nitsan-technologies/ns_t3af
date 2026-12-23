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

namespace NITSAN\NsT3AF\Tests\Unit\Agent;

use NITSAN\NsT3AF\Agent\Service\AgentArticlePreview;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 */
final class AgentArticlePreviewTest extends TestCase
{
    private const ARTICLE = [
        'title' => 'Logistik in Indien',
        'intro' => 'Indien wächst als Logistikmarkt.',
        'sections' => [
            [
                'heading' => 'Bedeutung des Logistiksektors',
                'lead' => 'Der Sektor verbindet Industrie und Handel.',
                'paragraphs' => ['Häfen und Bahnstrecken tragen den Warenverkehr.'],
                'list' => ['ordered' => false, 'items' => ['Seehäfen', 'Inlandsterminals']],
                'table' => [
                    'headers' => ['Weg', 'Rolle'],
                    'rows' => [['cells' => ['Schiene', 'Massengut']]],
                ],
            ],
        ],
        'sources' => [
            ['label' => 'World Bank', 'url' => 'https://example.test/logistics'],
        ],
    ];

    #[Test]
    public function theCardShowsTitleIntroAndHeadingsInsteadOfJson(): void
    {
        $json = json_encode(self::ARTICLE, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        $text = AgentArticlePreview::format($json);

        self::assertStringStartsWith('Logistik in Indien', $text);
        self::assertStringContainsString("Intro\nIndien wächst als Logistikmarkt.", $text);
        self::assertStringContainsString('Bedeutung des Logistiksektors', $text);
        self::assertStringContainsString('- Seehäfen', $text);
        self::assertStringContainsString('Weg | Rolle', $text);
        self::assertStringContainsString('World Bank — https://example.test/logistics', $text);
        self::assertStringNotContainsString('"sections"', $text);
        self::assertStringNotContainsString('{', $text);
    }

    #[Test]
    public function aCustomArticleJsonIsKeptForApply(): void
    {
        $draft = json_encode(self::ARTICLE, JSON_THROW_ON_ERROR);
        $edit = json_encode(['title' => 'Neu', 'sections' => [['heading' => 'Eins']]], JSON_THROW_ON_ERROR);
        $resolved = AgentArticlePreview::resolveEdit($edit, $draft);

        self::assertFalse($resolved['fellBackToDraft']);
        self::assertSame($edit, $resolved['payload']);
    }

    #[Test]
    public function readableCustomTextFallsBackToTheDraftJson(): void
    {
        $draft = json_encode(self::ARTICLE, JSON_THROW_ON_ERROR);
        $resolved = AgentArticlePreview::resolveEdit(AgentArticlePreview::format($draft), $draft);

        self::assertTrue($resolved['fellBackToDraft']);
        self::assertSame($draft, $resolved['payload']);
    }
}
