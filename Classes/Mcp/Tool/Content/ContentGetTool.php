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
readonly class ContentGetTool implements McpNonAiToolInterface
{
    public function __construct(
        private RecordService $recordService,
        private TcaSchemaService $tcaSchemaService,
        private PageAccessService $pageAccess,
    ) {}

    #[McpTool(
        name: 'content_get',
        description: 'Get a single content element by its uid.'
            . ' Use selectFields (comma-separated) to choose which fields to return.',
    )]
    public function execute(int $uid, string $selectFields = ''): string
    {
        $translationConfig = $this->tcaSchemaService->getTranslationConfig('tt_content');
        $fields = $this->resolveSelectFields($selectFields);

        $languageField = $translationConfig['languageField'];
        if ($languageField !== null && !in_array($languageField, $fields, true)) {
            $fields[] = $languageField;
        }

        $transOrigPointerField = $translationConfig['transOrigPointerField'];
        if ($transOrigPointerField !== null && !in_array($transOrigPointerField, $fields, true)) {
            $fields[] = $transOrigPointerField;
        }

        $record = $this->recordService->findByUid('tt_content', $uid, $fields);

        if ($record === null) {
            $asPage = $this->recordService->findByUid('pages', $uid, ['uid', 'l10n_parent']);
            if (is_array($asPage)) {
                throw new \InvalidArgumentException(
                    sprintf(
                        'Uid %d is a page, not a content element. Use pages_get for that uid. '
                        . 'List content with content_list on the default-language page (l10n_parent or the open page) and sysLanguageUid.',
                        $uid,
                    ),
                    1790600011,
                );
            }
            throw new \InvalidArgumentException(
                $this->pageAccess->isUnrestricted()
                    ? 'Content element not found'
                    : 'Content element not found or you don\'t have access to its page.',
                1790600010,
            );
        }

        $sysLanguageUid = $record[$languageField ?? ''] ?? -1;
        if (
            $languageField !== null
            && $transOrigPointerField !== null
            && (is_int($sysLanguageUid) || is_string($sysLanguageUid))
            && (int) $sysLanguageUid === 0
        ) {
            $record['translations'] = $this->recordService->findTranslations(
                'tt_content',
                $uid,
                $languageField,
                $transOrigPointerField,
            );
        }

        return json_encode($record, JSON_THROW_ON_ERROR);
    }

    /**
     * @return list<string>
     */
    private function resolveSelectFields(string $selectFields): array
    {
        if ($selectFields === '') {
            return $this->tcaSchemaService->getReadFields('tt_content');
        }

        $requested = array_map('trim', explode(',', $selectFields));
        $readable = $this->tcaSchemaService->getReadFields('tt_content');
        $system = $this->tcaSchemaService->getOptionalSystemReadFields('tt_content');
        $allowed = array_merge(['uid', 'pid'], $readable, $system);
        $valid = array_values(array_intersect($requested, $allowed));

        return $valid !== []
            ? array_values(array_unique(array_merge(['uid', 'pid'], $valid)))
            : $this->tcaSchemaService->getReadFields('tt_content');
    }
}
