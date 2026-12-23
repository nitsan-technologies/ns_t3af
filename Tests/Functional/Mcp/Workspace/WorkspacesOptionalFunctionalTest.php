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

namespace NITSAN\NsT3AF\Tests\Functional\Mcp\Workspace;

use NITSAN\NsT3AF\Agent\Context\AgentContextPresenter;
use NITSAN\NsT3AF\Mcp\Service\DataHandlerService;
use NITSAN\NsT3AF\Mcp\Service\WorkspaceListService;
use NITSAN\NsT3AF\Mcp\Service\WorkspaceProvisionService;
use PHPUnit\Framework\Attributes\Test;
use TYPO3\CMS\Core\Authentication\BackendUserAuthentication;
use TYPO3\CMS\Core\Context\Context;
use TYPO3\CMS\Core\Context\WorkspaceAspect;
use TYPO3\CMS\Core\Utility\ExtensionManagementUtility;
use TYPO3\CMS\Core\Utility\GeneralUtility;
use TYPO3\TestingFramework\Core\Functional\FunctionalTestCase;

/**
 * Smoke coverage for a TYPO3 instance that does not load EXT:workspaces.
 */
final class WorkspacesOptionalFunctionalTest extends FunctionalTestCase
{
    private const SITE_ROOT_PAGE_ID = 1;

    private const ADMIN_UID = 1;

    protected array $coreExtensionsToLoad = [
        'frontend',
        'scheduler',
        'extensionmanager',
    ];

    protected array $testExtensionsToLoad = [
        'nitsan/ns-license',
        'ns_t3af',
    ];

    /**
     * @var array<string, non-empty-string>
     */
    protected array $pathsToLinkInTestInstance = [
        'typo3conf/ext/ns_t3af/Tests/Functional/Fixtures/Sites' => 'typo3conf/sites',
    ];

    protected function setUp(): void
    {
        parent::setUp();
        $this->importCSVDataSet(__DIR__ . '/../../Fixtures/pages.csv');
        $this->importCSVDataSet(__DIR__ . '/../../Fixtures/be_users.csv');
        GeneralUtility::makeInstance(Context::class)->setAspect(
            'workspace',
            new WorkspaceAspect(0),
        );
        $this->setUpFrontendRootPage(self::SITE_ROOT_PAGE_ID);
    }

    #[Test]
    public function moduleFlagsStayOffAndAWriteLandsOnLive(): void
    {
        self::assertFalse(ExtensionManagementUtility::isLoaded('workspaces'));

        $backendUser = $this->setUpBackendUser(self::ADMIN_UID);
        self::assertInstanceOf(BackendUserAuthentication::class, $backendUser);

        /** @var WorkspaceListService $workspaceListService */
        $workspaceListService = $this->get(WorkspaceListService::class);
        /** @var WorkspaceProvisionService $workspaceProvisionService */
        $workspaceProvisionService = $this->get(WorkspaceProvisionService::class);

        $workspacesLoaded = $workspaceListService->isWorkspacesExtensionLoaded();
        $hasDraftWorkspace = $workspaceProvisionService->hasDraftWorkspace();
        $canCreateWorkspace = $workspaceProvisionService->canUserCreateWorkspaces($backendUser);
        $workspaces = $workspaceListService->list();

        self::assertFalse($workspacesLoaded);
        self::assertFalse($hasDraftWorkspace);
        self::assertFalse($canCreateWorkspace);
        self::assertCount(1, $workspaces);
        self::assertSame(0, $workspaces[0]['uid']);

        /** @var AgentContextPresenter $agentContextPresenter */
        $agentContextPresenter = $this->get(AgentContextPresenter::class);
        $agentContext = $agentContextPresenter->present(['pageId' => self::SITE_ROOT_PAGE_ID], $backendUser);
        self::assertArrayHasKey('workspace', $agentContext['details']);
        self::assertNull($agentContext['details']['workspace']);
        self::assertSame([], array_values(array_filter(
            is_array($agentContext['chips'] ?? null) ? $agentContext['chips'] : [],
            static fn(array $chip): bool => ($chip['key'] ?? '') === 'workspace',
        )));
        self::assertStringNotContainsString('Workspace:', AgentContextPresenter::promptBlock($agentContext));

        /** @var DataHandlerService $dataHandlerService */
        $dataHandlerService = $this->get(DataHandlerService::class);
        $uid = $dataHandlerService->createRecord('tt_content', self::SITE_ROOT_PAGE_ID, [
            'CType' => 'text',
            'header' => 'Live write without workspaces',
            'colPos' => 0,
            'hidden' => 0,
        ]);

        $row = $this->getConnectionPool()->getConnectionForTable('tt_content')->select(
            ['header', 't3ver_wsid'],
            'tt_content',
            ['uid' => $uid],
        )->fetchAssociative();

        self::assertIsArray($row);
        self::assertSame('Live write without workspaces', $row['header']);
        self::assertSame(0, (int) $row['t3ver_wsid']);
    }
}
