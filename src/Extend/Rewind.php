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
use Flarum\Extension\ExtensionManager;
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

    /**
     * Register a personal Rewind metric class.
     *
     * @param class-string<RewindMetric> $metric
     */
    public function userMetric(string $metric): self
    {
        $this->userMetrics[] = $metric;

        return $this;
    }

    /**
     * Register a community Rewind metric class.
     *
     * @param class-string<CommunityMetric> $metric
     */
    public function communityMetric(string $metric): self
    {
        $this->communityMetrics[] = $metric;

        return $this;
    }

    /**
     * Document a metric variable in the admin Blade template cheatsheet.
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

    public function extend(Container $container, ?Extension $extension = null): void
    {
        $this->registerMetrics($container, MetricRegistry::class, RewindMetric::class, $this->userMetrics);
        $this->registerMetrics($container, CommunityMetricRegistry::class, CommunityMetric::class, $this->communityMetrics);

        if ($this->templateVariables !== [] || $this->userMetrics !== [] || $this->communityMetrics !== []) {
            $templateVariables = $this->templateVariables;
            $userMetrics = $this->userMetrics;
            $communityMetrics = $this->communityMetrics;

            $registerVariables = function (TemplateVariableRegistry $registry, Container $container) use (
                $templateVariables,
                $userMetrics,
                $communityMetrics
            ): void {
                foreach ($templateVariables as $entry) {
                    $registry->addVariable($entry['variable'], $entry['description'], $entry['group']);
                }

                $extensions = $container->bound(ExtensionManager::class)
                    ? $container->make(ExtensionManager::class)
                    : null;

                foreach ($userMetrics as $metricClass) {
                    $metric = $container->make($metricClass);
                    if ($metric instanceof RewindMetric && $this->isMetricAvailable($metric->requiredExtension(), $extensions)) {
                        $registry->addCustomMetric($metric->key(), 'user');
                    }
                }

                foreach ($communityMetrics as $metricClass) {
                    $metric = $container->make($metricClass);
                    if ($metric instanceof CommunityMetric && $this->isMetricAvailable($metric->requiredExtension(), $extensions)) {
                        $registry->addCustomMetric($metric->key(), 'community');
                    }
                }
            };

            $container->resolving(TemplateVariableRegistry::class, $registerVariables);
            if ($container->resolved(TemplateVariableRegistry::class)) {
                $registerVariables($container->make(TemplateVariableRegistry::class), $container);
            }
        }
    }

    private function isMetricAvailable(?string $requiredExtension, ?ExtensionManager $extensions): bool
    {
        if (! $requiredExtension) {
            return true;
        }

        return $extensions !== null && $extensions->isEnabled($requiredExtension);
    }

    /**
     * @param class-string<MetricRegistry|CommunityMetricRegistry> $registryClass
     * @param class-string<RewindMetric|CommunityMetric> $interfaceClass
     * @param list<class-string> $metricClasses
     */
    private function registerMetrics(Container $container, string $registryClass, string $interfaceClass, array $metricClasses): void
    {
        if ($metricClasses === []) {
            return;
        }

        $register = function (object $registry, Container $container) use ($interfaceClass, $metricClasses): void {
            foreach ($metricClasses as $metricClass) {
                $metric = $container->make($metricClass);

                if (! $metric instanceof $interfaceClass) {
                    throw new InvalidArgumentException(sprintf('%s must implement %s.', $metricClass, $interfaceClass));
                }

                if ($registry instanceof MetricRegistry && $metric instanceof RewindMetric) {
                    $registry->addMetric($metric);
                } elseif ($registry instanceof CommunityMetricRegistry && $metric instanceof CommunityMetric) {
                    $registry->addMetric($metric);
                }
            }
        };

        $container->resolving($registryClass, $register);
        if ($container->resolved($registryClass)) {
            $register($container->make($registryClass), $container);
        }
    }
}
