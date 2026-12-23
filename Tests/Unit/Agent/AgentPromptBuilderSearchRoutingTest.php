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

use NITSAN\NsT3AF\Agent\Service\AgentLanguageResolver;
use NITSAN\NsT3AF\Agent\Service\AgentPromptBuilder;
use NITSAN\NsT3AF\Agent\Service\QueueAutomationStatus;
use NITSAN\NsT3AF\Domain\Repository\BrandContextProfileRepositoryInterface;
use NITSAN\NsT3AF\Service\BrandContextAssembler;
use NITSAN\NsT3AF\Service\BrandContextProfileOverrideReaderInterface;
use NITSAN\NsT3AF\Service\BrandContextResolver;
use NITSAN\NsT3AF\Service\SiteStorageContext;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\Site\SiteFinder;

/**
 * @internal
 */
final class AgentPromptBuilderSearchRoutingTest extends TestCase
{
    #[Test]
    public function aRuleForTheSearchIsAnAiSearchChangeNotAChatbotChange(): void
    {
        $prompt = $this->prompt();

        self::assertStringContainsString(
            'a rule for the search, the search box or the search answers is an AI Search change (t3as_search_settings), never a chatbot change',
            $prompt,
        );
        self::assertStringContainsString('"our search", "the search", "search box", "search answers" and "AI search" mean AI Search', $prompt);
        self::assertStringContainsString('call t3as_search_settings_get first, keep the existing instructions text as it is', $prompt);
        self::assertStringContainsString('resultStyle shortAnswer or longAnswer', $prompt);
        self::assertStringContainsString('do not ask in text whether to proceed', $prompt);
    }

    #[Test]
    public function aPermissionRefusalIsRepeatedWithoutAFolderOffer(): void
    {
        $prompt = $this->prompt();

        self::assertStringContainsString(
            'Offer to save that folder in the AI Search settings only when no tool has refused for permission.',
            $prompt,
        );
        self::assertStringContainsString(
            'When a tool returns "Record modification is not permitted for your backend user group.", repeat that sentence to the editor and stop',
            $prompt,
        );
        self::assertStringContainsString('do not offer a folder, do not offer to change the AI Search settings', $prompt);
    }

    #[Test]
    public function aMostAskedQuestionsRequestUsesTheUsageCountsNotTheSuggestedQuestions(): void
    {
        $prompt = $this->prompt();

        self::assertStringContainsString('call t3cs_usage_analytics_summary and give its counts', $prompt);
        self::assertStringContainsString('No tool lists the individual questions visitors asked', $prompt);
        self::assertStringContainsString('do not call t3as_list_predefined_questions for it', $prompt);
    }

    private function prompt(): string
    {
        $siteFinder = $this->createMock(SiteFinder::class);
        $siteFinder->method('getAllSites')->willReturn([]);
        $connectionPool = $this->createMock(ConnectionPool::class);
        $connectionPool->method('getConnectionForTable')->willThrowException(new \RuntimeException('no database'));
        $builder = new AgentPromptBuilder(
            new BrandContextResolver(
                $this->createMock(BrandContextProfileRepositoryInterface::class),
                new SiteStorageContext($siteFinder),
                $this->createMock(BrandContextProfileOverrideReaderInterface::class),
            ),
            (new ReflectionClass(BrandContextAssembler::class))->newInstanceWithoutConstructor(),
            new AgentLanguageResolver($siteFinder),
            new QueueAutomationStatus($connectionPool),
        );

        return $builder->buildSystemPrompt(['pageId' => 0]);
    }
}
