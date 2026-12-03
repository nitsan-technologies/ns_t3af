<?php

/**
 * SPDX-License-Identifier: GPL-2.0-or-later
 */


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

namespace NITSAN\NsT3AF\Mcp\Tool\Content;

use const JSON_THROW_ON_ERROR;

use Mcp\Server\Capability\Attribute\McpTool;
use NITSAN\NsT3AF\Mcp\Attribute\McpToolSeverity;
use NITSAN\NsT3AF\Mcp\Contract\McpNonAiToolInterface;
use NITSAN\NsT3AF\Mcp\Enum\ToolSeverity;
use NITSAN\NsT3AF\Mcp\Service\PageAccessService;
use NITSAN\NsT3AF\Mcp\Service\RecordService;
use NITSAN\NsT3AF\Mcp\Service\TcaSchemaService;

#[McpToolSeverity(ToolSeverity::Read)]
readonly class ContentListTool implements McpNonAiToolInterface
{
    public function __construct(
        private RecordService $recordService,
        private TcaSchemaService $tcaSchemaService,
        private PageAccessService $pageAccess,
    ) {}

    #[McpTool(
        name: 'content_list',
        description: 'List content elements by page ID with pagination. Use sysLanguageUid to filter by language (0 = default, -1 = all).'
            . ' Use selectFields (comma-separated) to choose which fields to return.',
    )]
    public function execute(int $pid, int $limit = 20, int $offset = 0, int $sysLanguageUid = -1, string $selectFields = ''): string
    {
        // Overlay translation pages (l10n_parent > 0) do not host tt_content rows; content lives on
        // the default-language page with sys_language_uid set. Remap so "German content of page 70"
        // lists the overlays on pid = l10n_parent instead of an empty list. When the caller did not
        // pass a language filter, default to that overlay page's own language.
        if ($pid > 0 && !$this->recordService->parentPageExists($pid)) {
            return json_encode(['error' => 'Page not found', 'pageId' => $pid], JSON_THROW_ON_ERROR);
        }

        if ($pid > 0) {
            $page = $this->recordService->findByUid('pages', $pid, ['uid', 'l10n_parent', 'sys_language_uid']);
            $defaultPid = is_array($page) ? (int) ($page['l10n_parent'] ?? 0) : 0;
            if ($defaultPid > 0) {
                if ($sysLanguageUid < 0 && is_array($page)) {
                    $sysLanguageUid = (int) ($page['sys_language_uid'] ?? -1);
                }
                $pid = $defaultPid;
            }
        }

        if ($pid > 0 && !$this->pageAccess->canReadPage($pid)) {
            return json_encode(['error' => PageAccessService::ACCESS_DENIED_MESSAGE, 'pageId' => $pid], JSON_THROW_ON_ERROR);
        }

        $translationConfig = $this->tcaSchemaService->getTranslationConfig('tt_content');

        if ($selectFields !== '') {
            $requested = array_map('trim', explode(',', $selectFields));
            $readable = $this->tcaSchemaService->getReadFields('tt_content');
            $allowed = array_merge(['uid', 'pid'], $readable);
            $valid = array_values(array_intersect($requested, $allowed));
            $fields = $valid !== []
                ? array_values(array_unique(array_merge(['uid', 'pid'], $valid)))
                : $this->tcaSchemaService->getContentListFields();
        } else {
            $fields = $this->tcaSchemaService->getContentListFields();
        }

        $languageField = $translationConfig['languageField'];
        if ($languageField !== null && !in_array($languageField, $fields, true)) {
            $fields[] = $languageField;
        }

        $transOrigPointerField = $translationConfig['transOrigPointerField'];
        if ($transOrigPointerField !== null && !in_array($transOrigPointerField, $fields, true)) {
            $fields[] = $transOrigPointerField;
        }

        $result = $this->recordService->findByPid(
            'tt_content',
            $pid,
            $limit,
            $offset,
            $fields,
            $sysLanguageUid >= 0 && $languageField !== null ? $sysLanguageUid : null,
            $sysLanguageUid >= 0 ? $languageField : null,
        );

        return json_encode($result, JSON_THROW_ON_ERROR);
    }
}
