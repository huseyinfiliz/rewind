<?php

/*
 * This file is part of huseyinfiliz/rewind.
 *
 * Copyright (c) 2026 Hüseyin Filiz.
 *
 * For the full copyright and license information, please view the LICENSE.md
 * file that was distributed with this source code.
 */

namespace HuseyinFiliz\Rewind\Extend;

use Flarum\Extend\ExtenderInterface;
use Flarum\Extension\Extension;
use HuseyinFiliz\Rewind\Community\CommunityMetric;
use HuseyinFiliz\Rewind\Community\CommunityMetricRegistry;
use HuseyinFiliz\Rewind\Metric\MetricRegistry;
use HuseyinFiliz\Rewind\Metric\RewindMetric;
use HuseyinFiliz\Rewind\Template\TemplateVariableRegistry;
use Illuminate\Contracts\Container\Container;
use InvalidArgumentException;

class Rewind implements ExtenderInterface
{
    /** @var list<class-string<RewindMetric>> */
    protected array $userMetrics = [];

    /** @var list<class-string<CommunityMetric>> */
    protected array $communityMetrics = [];

    /** @var list<array{variable: string, description: string, group: string}> */
    protected array $templateVariables = [];

    /** @var list<array{key: string, title: string, icon: string}> */
    protected array $templateVariableGroups = [];

    /**
     * Register a custom personal Rewind metric class.
     *
     * @param class-string<RewindMetric> $metricClass
     */
    public function userMetric(string $metricClass): self
    {
        $this->userMetrics[] = $metricClass;

        return $this;
    }

    /**
     * Register a custom community Rewind metric class.
     *
     * @param class-string<CommunityMetric> $metricClass
     */
    public function communityMetric(string $metricClass): self
    {
        $this->communityMetrics[] = $metricClass;

        return $this;
    }

    /**
     * Document a Blade template variable in the admin cheatsheet.
     */
    public function templateVariable(
        string $variable,
        string $description,
        string $group = TemplateVariableRegistry::GROUP_EXTENSIONS,
    ): self {
        $this->templateVariables[] = [
            'variable' => $variable,
            'description' => $description,
            'group' => $group,
        ];

        return $this;
    }

    /**
     * Define metadata for a custom Blade template variable group card.
     */
    public function templateVariableGroup(string $key, string $title, string $icon = 'fas fa-puzzle-piece'): self
    {
        $this->templateVariableGroups[] = [
            'key' => $key,
            'title' => $title,
            'icon' => $icon,
        ];

        return $this;
    }

    public function extend(Container $container, ?Extension $extension = null): void
    {
        if ($this->userMetrics !== []) {
            $metricClasses = $this->userMetrics;
            $this->whenResolved($container, MetricRegistry::class, function (MetricRegistry $registry, Container $container) use ($metricClasses): void {
                foreach ($metricClasses as $metricClass) {
                    $metric = $container->make($metricClass);

                    if (! $metric instanceof RewindMetric) {
                        throw new InvalidArgumentException(sprintf('%s must implement %s.', $metricClass, RewindMetric::class));
                    }

                    $registry->addMetric($metric, true);
                }
            });
        }

        if ($this->communityMetrics !== []) {
            $metricClasses = $this->communityMetrics;
            $this->whenResolved($container, CommunityMetricRegistry::class, function (CommunityMetricRegistry $registry, Container $container) use ($metricClasses): void {
                foreach ($metricClasses as $metricClass) {
                    $metric = $container->make($metricClass);

                    if (! $metric instanceof CommunityMetric) {
                        throw new InvalidArgumentException(sprintf('%s must implement %s.', $metricClass, CommunityMetric::class));
                    }

                    $registry->addMetric($metric, true);
                }
            });
        }

        if ($this->templateVariables !== [] || $this->templateVariableGroups !== []) {
            $groups = $this->templateVariableGroups;
            $variables = $this->templateVariables;
            $this->whenResolved($container, TemplateVariableRegistry::class, function (TemplateVariableRegistry $registry) use ($groups, $variables): void {
                foreach ($groups as $group) {
                    $registry->defineGroup($group['key'], $group['title'], $group['icon']);
                }

                foreach ($variables as $entry) {
                    $registry->addVariable($entry['variable'], $entry['description'], $entry['group']);
                }
            });
        }
    }

    /**
     * Run a registration callback whether the target service has already been resolved or not.
     */
    private function whenResolved(Container $container, string $abstract, callable $callback): void
    {
        if ($container->resolved($abstract)) {
            $callback($container->make($abstract), $container);
        } else {
            $container->resolving($abstract, $callback);
        }
    }
}
