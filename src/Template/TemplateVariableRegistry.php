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

class TemplateVariableRegistry
{
    public const GROUP_CONTEXT = 'context';
    public const GROUP_USER_ACTIVITY = 'user_activity';
    public const GROUP_SOCIAL_CONTENT = 'social_content';
    public const GROUP_COMMUNITY = 'community';
    public const GROUP_EXTENSIONS = 'extensions';

    /** @var array<string, array{title: string, icon: string}> */
    private const GROUP_META = [
        self::GROUP_CONTEXT => ['title' => 'User & Forum Context', 'icon' => 'fas fa-user'],
        self::GROUP_USER_ACTIVITY => ['title' => 'User Activity Metrics', 'icon' => 'fas fa-chart-bar'],
        self::GROUP_SOCIAL_CONTENT => ['title' => 'Social & Content', 'icon' => 'fas fa-heart'],
        self::GROUP_COMMUNITY => ['title' => 'Community Metrics', 'icon' => 'fas fa-users'],
        self::GROUP_EXTENSIONS => ['title' => 'Extension Metrics', 'icon' => 'fas fa-puzzle-piece'],
    ];

    /** @var list<array{variable: string, description: string, group: string}> */
    protected array $variables = [];

    /** @var array<string, string> key => scope ('user'|'community') */
    protected array $customMetrics = [];

    public function addVariable(string $variable, string $description, string $group = self::GROUP_EXTENSIONS): void
    {
        $this->variables[] = [
            'variable' => $variable,
            'description' => $description,
            'group' => $group !== '' ? $group : self::GROUP_EXTENSIONS,
        ];
    }

    public function addCustomMetric(string $key, string $scope): void
    {
        $this->customMetrics[$key] = $scope;
    }

    /**
     * @return list<array{key: string, title: string, icon: string, variables: list<array{variable: string, description: string}>}>
     */
    public function getGroups(): array
    {
        /** @var array<string, array{key: string, title: string, icon: string, variables: list<array{variable: string, description: string}>}> $grouped */
        $grouped = [];

        foreach ($this->variables as $entry) {
            $group = $entry['group'];
            $this->ensureGroup($grouped, $group);
            $grouped[$group]['variables'][] = [
                'variable' => $entry['variable'],
                'description' => $entry['description'],
            ];
        }

        foreach ($this->customMetrics as $key => $scope) {
            if ($this->hasVariableForMetric($key)) {
                continue;
            }

            $group = self::GROUP_EXTENSIONS;
            $this->ensureGroup($grouped, $group);
            $grouped[$group]['variables'][] = [
                'variable' => "\$metrics['{$key}']",
                'description' => $scope === 'community' ? 'Custom community metric' : 'Custom user metric',
            ];
        }

        return array_values($grouped);
    }

    /**
     * @param array<string, array{key: string, title: string, icon: string, variables: list<array{variable: string, description: string}>}> $grouped
     */
    private function ensureGroup(array &$grouped, string $group): void
    {
        if (isset($grouped[$group])) {
            return;
        }

        $meta = self::GROUP_META[$group] ?? ['title' => $group, 'icon' => 'fas fa-puzzle-piece'];
        $grouped[$group] = [
            'key' => $group,
            'title' => $meta['title'],
            'icon' => $meta['icon'],
            'variables' => [],
        ];
    }

    private function hasVariableForMetric(string $key): bool
    {
        $needle = "['{$key}']";
        $altNeedle = "[\"{$key}\"]";

        foreach ($this->variables as $entry) {
            if (str_contains($entry['variable'], $needle) || str_contains($entry['variable'], $altNeedle)) {
                return true;
            }
        }

        return false;
    }
}
