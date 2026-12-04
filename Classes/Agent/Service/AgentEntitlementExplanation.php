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

use NITSAN\NsT3AF\Agent\Entitlement\EntitlementResolver;
use NITSAN\NsT3AF\Agent\PremiumCatalog\PremiumCatalogEntry;
use NITSAN\NsT3AF\Utility\ModuleTabUtility;
use TYPO3\CMS\Backend\Routing\UriBuilder;
use TYPO3\CMS\Core\Authentication\BackendUserAuthentication;

/**
 * In-conversation explanation when a locked tool is activated.
 *
 * @internal
 */
final readonly class AgentEntitlementExplanation
{
    private const LOCK_KIND_EXTENSION = 'extension';
    private const LOCK_KIND_LICENCE = 'licence';
    private const LOCK_KIND_PLAN = 'plan';
    private const LOCK_KIND_SEVERITY = 'severity';
    private const LOCK_KIND_COMPOSER = 'composer';
    private const LOCK_KIND_GROUP = 'group';

    public function __construct(
        private EntitlementResolver $entitlementResolver,
        private ModuleTabUtility $moduleTabUtility,
        private UriBuilder $uriBuilder,
        private AgentTranslator $translator,
        private AgentLanguageResolver $languageResolver,
    ) {}

    /**
     * @param array<string, mixed> $tool
     */
    public function buildMessage(array $tool): string
    {
        return match ($this->resolveLockKind($tool)) {
            self::LOCK_KIND_PLAN => $this->buildPlanLockedMessage($tool),
            self::LOCK_KIND_SEVERITY => $this->buildSeverityLockedMessage($tool),
            self::LOCK_KIND_COMPOSER => $this->buildComposerLockedMessage($tool),
            self::LOCK_KIND_GROUP => $this->translator->translate('agent.entitlement.groupLockedLead', [$this->toolLabel($tool)]),
            self::LOCK_KIND_LICENCE => $this->translator->translate('agent.tool.licenceUnavailable', [
                (string) ($tool['ownerLabel'] ?? $tool['ownerExtensionKey'] ?? ''),
            ]),
            default => $this->buildExtensionLockedMessage($tool),
        };
    }

    /**
     * @param array<string, mixed> $tool
     * @return array<string, mixed>
     */
    public function buildMeta(array $tool): array
    {
        $ownerKey = (string) ($tool['ownerExtensionKey'] ?? 'ns_t3af');
        $lockKind = $this->resolveLockKind($tool);

        if (in_array($lockKind, [self::LOCK_KIND_PLAN, self::LOCK_KIND_SEVERITY, self::LOCK_KIND_COMPOSER, self::LOCK_KIND_GROUP], true)) {
            return [
                'type' => 'info',
                'tool' => (string) ($tool['name'] ?? ''),
                'owner' => $ownerKey,
                'lockKind' => $lockKind,
            ];
        }

        return [
            'type' => 'locked',
            'tool' => (string) ($tool['name'] ?? ''),
            'owner' => $ownerKey,
            'ownerLabel' => (string) ($tool['ownerLabel'] ?? $ownerKey),
            'toolCount' => $this->entitlementResolver->getToolCount($ownerKey),
            'settingsHref' => $this->settingsHref(),
            'settingsLabel' => $this->translator->translate('agent.modal.settings'),
            'lockKind' => $lockKind,
        ];
    }

    /**
     * @param array<string, mixed> $tool
     */
    private function buildExtensionLockedMessage(array $tool): string
    {
        $ownerKey = (string) ($tool['ownerExtensionKey'] ?? 'ns_t3af');
        $toolName = $this->toolLabel($tool);
        $ownerLabel = (string) ($tool['ownerLabel'] ?? $ownerKey);
        $toolCount = $this->entitlementResolver->getToolCount($ownerKey);
        $lockReason = trim((string) ($tool['lockReason'] ?? ''));

        $parts = [
            $this->translator->translate('agent.entitlement.lockedLead', [$toolName, $ownerLabel]),
        ];

        if ($toolCount > 0) {
            $parts[] = $this->translator->translate('agent.entitlement.toolCount', [$toolCount, $ownerLabel]);
        }

        if ($lockReason !== '') {
            $parts[] = $lockReason;
        }

        $parts[] = $this->translator->translate('agent.entitlement.settingsHint', [$this->settingsHref()]);

        return implode("\n\n", $parts);
    }

    /**
     * `find_tools` matched a capability from a premium extension that is not installed on this
     * site at all (so there is no real tool/lockKind to build from — see {@see PremiumCatalogEntry}).
     */
    public function buildNotPurchasedMessage(PremiumCatalogEntry $entry, ?BackendUserAuthentication $user = null): string
    {
        $infoUrl = $entry->infoUrl($this->languageResolver->resolveBackendIsoCode($user));

        if ($entry->upgradeFromFree) {
            return implode("\n\n", [
                $this->translator->translate('agent.entitlement.freeUpgradeLead'),
                $this->translator->translate('agent.entitlement.notPurchasedHint', [$infoUrl]),
            ]);
        }

        $parts = [
            $this->translator->translate('agent.entitlement.notPurchasedLead', [$entry->label]),
        ];

        if ($entry->tagline !== '') {
            $parts[] = $entry->tagline;
        }

        $parts[] = $this->translator->translate('agent.entitlement.notPurchasedHint', [$infoUrl]);

        return implode("\n\n", $parts);
    }

    /**
     * Editor label ("Find images without alt text"), not the tool id.
     *
     * @param array<string, mixed> $tool
     */
    private function toolLabel(array $tool): string
    {
        $label = trim((string) ($tool['editorLabel'] ?? ''));

        return $label !== '' ? $label : (string) ($tool['name'] ?? '');
    }

    /**
     * @param array<string, mixed> $tool
     */
    private function buildPlanLockedMessage(array $tool): string
    {
        $toolName = $this->toolLabel($tool);
        $severityLabel = strtolower((string) ($tool['severityLabel'] ?? $tool['severity'] ?? 'write'));

        return $this->translator->translate('agent.entitlement.planLockedLead', [$toolName, $severityLabel]);
    }

    /**
     * @param array<string, mixed> $tool
     */
    private function buildComposerLockedMessage(array $tool): string
    {
        $toolName = $this->toolLabel($tool);
        $lockReason = trim((string) ($tool['lockReason'] ?? ''));

        $parts = [$this->translator->translate('agent.entitlement.composerLockedLead', [$toolName])];
        if ($lockReason !== '') {
            $parts[] = $lockReason;
        }

        return implode("\n\n", $parts);
    }

    /**
     * @param array<string, mixed> $tool
     */
    private function buildSeverityLockedMessage(array $tool): string
    {
        $toolName = $this->toolLabel($tool);
        $lockReason = trim((string) ($tool['lockReason'] ?? ''));

        $parts = [$this->translator->translate('agent.entitlement.severityLockedLead', [$toolName])];
        if ($lockReason !== '') {
            $parts[] = $lockReason;
        }

        return implode("\n\n", $parts);
    }

    /**
     * @param array<string, mixed> $tool
     */
    private function resolveLockKind(array $tool): string
    {
        $lockKind = trim((string) ($tool['lockKind'] ?? ''));
        if ($lockKind !== '') {
            return $lockKind;
        }

        return self::LOCK_KIND_EXTENSION;
    }

    private function settingsHref(): string
    {
        $route = $this->moduleTabUtility->routeFor('aiAgent') ?? 't3af_dashboard.ai_agent';

        return (string) $this->uriBuilder->buildUriFromRoute($route);
    }

}
