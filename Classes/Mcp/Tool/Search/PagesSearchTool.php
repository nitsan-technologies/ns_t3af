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

namespace NITSAN\NsT3AF\Mcp\Tool\Search;

use const JSON_THROW_ON_ERROR;

use Mcp\Server\Capability\Attribute\McpTool;
use NITSAN\NsT3AF\Mcp\Attribute\McpToolSeverity;
use NITSAN\NsT3AF\Mcp\Contract\McpNonAiToolInterface;
use NITSAN\NsT3AF\Mcp\Enum\ToolSeverity;
use NITSAN\NsT3AF\Mcp\Service\RecordService;
use NITSAN\NsT3AF\Mcp\Service\TcaSchemaService;

#[McpToolSeverity(ToolSeverity::Read)]
readonly class PagesSearchTool implements McpNonAiToolInterface
{
    public function __construct(
        private RecordService $recordService,
        private TcaSchemaService $tcaSchemaService,
    ) {}

    #[McpTool(
        name: 'pages_search',
        description: 'Search pages by title or other fields. Pass a plain text string for LIKE matching on title'
            . ' (e.g. "hello") or a JSON object for advanced conditions'
            . ' (e.g. {"doktype":{"op":"eq","value":"1"}, "title":"Home"}).'
            . ' Supports operators: eq, neq, like, gt, gte, lt, lte, in, null, notNull.'
            . ' Use orderBy and orderDirection for sorting.'
            . ' Use selectFields (comma-separated) to choose which fields to return (same semantics as content_list).'
            . ' Leave pid unset to search the whole tree. A hidden page is included and is a real page.',
    )]
    public function execute(
        string $search,
        int $limit = 20,
        int $offset = 0,
        int $pid = -1,
        string $orderBy = '',
        string $orderDirection = 'ASC',
        string $selectFields = '',
    ): string {
        if (trim($search) === '') {
            // An empty term used to come back as a silent "nothing found"; say what is missing instead.
            return json_encode(['error' => 'Pass the text to look for in the "search" argument.'], JSON_THROW_ON_ERROR);
        }

        $readFields = $this->tcaSchemaService->getReadFields('pages');
        $allowedFields = array_merge(['uid', 'pid'], $readFields);
        try {
            $searchConditions = $this->parseSearch($search, $allowedFields);
        } catch (\InvalidArgumentException $e) {
            throw new \InvalidArgumentException('Invalid search parameter: ' . $e->getMessage(), 1790600005, $e);
        }

        if ($searchConditions === []) {
            return json_encode(['error' => 'No valid search conditions provided'], JSON_THROW_ON_ERROR);
        }

        $fields = $this->resolveSelectFields($selectFields, $readFields);

        [$resolvedOrderBy, $orderDirection] = SearchSortResolver::resolve($orderBy, $orderDirection, $allowedFields);

        $scopedPid = $pid >= 0 ? $pid : null;
        $result = $this->recordService->search(
            'pages',
            $searchConditions,
            $limit,
            $offset,
            $fields,
            $scopedPid,
            $resolvedOrderBy,
            $orderDirection,
        );

        // A name on another page, or a hidden page, must still be found.
        if ((int) ($result['total'] ?? 0) === 0 && ($scopedPid !== null || $this->excludesHiddenPages($searchConditions))) {
            unset($searchConditions['hidden']);
            $result = $this->recordService->search(
                'pages',
                $searchConditions,
                $limit,
                $offset,
                $fields,
                null,
                $resolvedOrderBy,
                $orderDirection,
            );
        }

        return json_encode($result, JSON_THROW_ON_ERROR);
    }

    /**
     * @param list<string> $defaultFields
     * @return list<string>
     */
    private function resolveSelectFields(string $selectFields, array $defaultFields): array
    {
        if ($selectFields === '') {
            return $defaultFields;
        }

        $requested = array_map('trim', explode(',', $selectFields));
        $allowed = array_merge(['uid', 'pid'], $defaultFields);
        $valid = array_values(array_intersect($requested, $allowed));

        return $valid !== []
            ? array_values(array_unique(array_merge(['uid', 'pid'], $valid)))
            : $defaultFields;
    }

    /**
     * @param list<string> $allowedFields
     * @return array<string, array{operator: string, value: string}>
     */
    private function parseSearch(string $search, array $allowedFields): array
    {
        /** @var array<string, mixed>|null $jsonData */
        $jsonData = json_decode($search, true);
        if (is_array($jsonData)) {
            return SearchConditionParser::fromArray($jsonData, $allowedFields);
        }

        return ['title' => ['operator' => 'like', 'value' => SearchConditionParser::plainTerm($search)]];
    }

    /**
     * @param array<string, array{operator: string, value: string}> $searchConditions
     */
    private function excludesHiddenPages(array $searchConditions): bool
    {
        $hidden = $searchConditions['hidden'] ?? null;
        if (!is_array($hidden)) {
            return false;
        }

        return ($hidden['operator'] ?? '') === 'eq' && (string) ($hidden['value'] ?? '') === '0';
    }
}
