<?php

/*
 * This file is part of huseyinfiliz/rewind.
 *
 * Copyright (c) 2026 Hüseyin Filiz.
 *
 * For the full copyright and license information, please view the LICENSE.md
 * file that was distributed with this source code.
 */

namespace HuseyinFiliz\Rewind\Template;

use HuseyinFiliz\Rewind\Community\CommunityMetricRegistry;
use HuseyinFiliz\Rewind\Metric\MetricRegistry;

class TemplateVariableRegistry
{
    public const GROUP_CONTEXT = 'context';
    public const GROUP_USER_ACTIVITY = 'user_activity';
    public const GROUP_SOCIAL_CONTENT = 'social_content';
    public const GROUP_COMMUNITY = 'community';
    public const GROUP_EXTENSIONS = 'extensions';

    /** @var array<string, string> */
    private const BUILTIN_GROUP_ICONS = [
        self::GROUP_CONTEXT => 'fas fa-user',
        self::GROUP_USER_ACTIVITY => 'fas fa-chart-bar',
        self::GROUP_SOCIAL_CONTENT => 'fas fa-heart',
        self::GROUP_COMMUNITY => 'fas fa-users',
        self::GROUP_EXTENSIONS => 'fas fa-puzzle-piece',
    ];

    /** @var list<array{variable: string, description: string, group: string}> */
    protected array $variables = [];

    /** @var array<string, array{title: string, icon: string}> */
    protected array $groupMeta = [];

    public function __construct(
        protected ?MetricRegistry $userMetrics = null,
        protected ?CommunityMetricRegistry $communityMetrics = null,
    ) {
    }

    public function addVariable(string $variable, string $description, string $group = self::GROUP_EXTENSIONS): void
    {
        $variable = trim($variable);
        $description = trim($description);
        $group = trim($group);

        if ($variable === '') {
            return;
        }

        if ($group === '') {
            $group = self::GROUP_EXTENSIONS;
        }

        foreach ($this->variables as $index => $existing) {
            if ($existing['group'] === $group && $existing['variable'] === $variable) {
                $this->variables[$index]['description'] = $description;

                return;
            }
        }

        $this->variables[] = [
            'variable' => $variable,
            'description' => $description,
            'group' => $group,
        ];
    }

    public function defineGroup(string $key, string $title, string $icon = 'fas fa-puzzle-piece'): void
    {
        $key = trim($key);
        $title = trim($title);
        $icon = trim($icon);

        if ($key === '' || $title === '') {
            return;
        }

        $safeIcon = preg_match('/^[a-z0-9 _-]+$/i', $icon) ? $icon : 'fas fa-puzzle-piece';

        $this->groupMeta[$key] = [
            'title' => $title,
            'icon' => $safeIcon,
        ];
    }

    /**
     * @return list<array{key: string, title: ?string, icon: string, variables: list<array{variable: string, description: ?string, scope?: 'user'|'community'}>}>
     */
    public function getGroups(): array
    {
        /** @var array<string, array{key: string, title: ?string, icon: string, variables: list<array{variable: string, description: ?string, scope?: 'user'|'community'}>}> $grouped */
        $grouped = [];

        foreach ($this->variables as $entry) {
            $group = $entry['group'];
            $this->ensureGroup($grouped, $group);
            $grouped[$group]['variables'][] = [
                'variable' => $entry['variable'],
                'description' => $entry['description'],
            ];
        }

        foreach ($this->userMetrics?->getAvailableCustomKeys() ?? [] as $key) {
            if ($this->hasVariableForMetric($key, 'user')) {
                continue;
            }

            $group = self::GROUP_EXTENSIONS;
            $this->ensureGroup($grouped, $group);
            $grouped[$group]['variables'][] = [
                'variable' => "\$metrics['{$key}']",
                'description' => null,
                'scope' => 'user',
            ];
        }

        foreach ($this->communityMetrics?->getAvailableCustomKeys() ?? [] as $key) {
            if ($this->hasVariableForMetric($key, 'community')) {
                continue;
            }

            $group = self::GROUP_EXTENSIONS;
            $this->ensureGroup($grouped, $group);
            $grouped[$group]['variables'][] = [
                'variable' => "\$metrics['{$key}']",
                'description' => null,
                'scope' => 'community',
            ];
        }

        return array_values($grouped);
    }

    /**
     * @param array<string, array{key: string, title: ?string, icon: string, variables: list<array{variable: string, description: ?string, scope?: 'user'|'community'}>}> $grouped
     */
    private function ensureGroup(array &$grouped, string $group): void
    {
        if (isset($grouped[$group])) {
            return;
        }

        $meta = $this->groupMeta[$group] ?? null;

        $grouped[$group] = [
            'key' => $group,
            'title' => $meta['title'] ?? (isset(self::BUILTIN_GROUP_ICONS[$group]) ? null : $group),
            'icon' => $meta['icon'] ?? self::BUILTIN_GROUP_ICONS[$group] ?? 'fas fa-puzzle-piece',
            'variables' => [],
        ];
    }

    private function hasVariableForMetric(string $key, string $scope): bool
    {
        $pattern = '/\$metrics\s*\[\s*[\'"]'.preg_quote($key, '/').'[\'"]\s*\]/';

        foreach ($this->variables as $entry) {
            if ($scope === 'user' && $entry['group'] === self::GROUP_COMMUNITY) {
                continue;
            }

            if ($scope === 'community' && in_array($entry['group'], [self::GROUP_CONTEXT, self::GROUP_USER_ACTIVITY, self::GROUP_SOCIAL_CONTENT], true)) {
                continue;
            }

            if (preg_match($pattern, $entry['variable']) === 1) {
                return true;
            }
        }

        return false;
    }
}
