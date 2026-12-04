<?php

/*
 * This file is part of huseyinfiliz/rewind.
 *
 * Copyright (c) 2026 Hüseyin Filiz.
 *
 * For the full copyright and license information, please view the LICENSE.md
 * file that was distributed with this source code.
 */

namespace HuseyinFiliz\Rewind\Tests\unit;

use Flarum\Extension\ExtensionManager;
use Flarum\User\User;
use HuseyinFiliz\Rewind\Community\CommunityMetric;
use HuseyinFiliz\Rewind\Community\CommunityMetricRegistry;
use HuseyinFiliz\Rewind\Extend\Rewind;
use HuseyinFiliz\Rewind\Metric\MetricRegistry;
use HuseyinFiliz\Rewind\Metric\RewindMetric;
use HuseyinFiliz\Rewind\Template\TemplateVariableRegistry;
use Illuminate\Container\Container;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use stdClass;

class ExtendRewindTest extends TestCase
{
    private function makeContainer(bool $extensionEnabled = true): Container
    {
        $container = new Container();
        $extensions = $this->createStub(ExtensionManager::class);
        $extensions->method('isEnabled')->willReturn($extensionEnabled);
        $container->instance(ExtensionManager::class, $extensions);
        $container->singleton(MetricRegistry::class);
        $container->singleton(CommunityMetricRegistry::class);
        $container->singleton(TemplateVariableRegistry::class);

        return $container;
    }

    #[Test]
    public function registers_user_and_community_metrics_on_registry_resolution()
    {
        $container = $this->makeContainer();

        (new Rewind())
            ->userMetric(StubUserMetric::class)
            ->communityMetric(StubCommunityMetric::class)
            ->extend($container);

        $userRegistry = $container->make(MetricRegistry::class);
        $communityRegistry = $container->make(CommunityMetricRegistry::class);

        $this->assertContains('stub_user_metric', $userRegistry->getAvailableKeys());
        $this->assertContains('stub_community_metric', $communityRegistry->availableKeys());
        $this->assertSame(['count' => 7], $communityRegistry->computeOne('stub_community_metric', 2025));
    }

    #[Test]
    public function registers_metrics_even_when_registries_are_already_resolved()
    {
        $container = $this->makeContainer();

        $userRegistry = $container->make(MetricRegistry::class);
        $communityRegistry = $container->make(CommunityMetricRegistry::class);

        (new Rewind())
            ->userMetric(StubUserMetric::class)
            ->communityMetric(StubCommunityMetric::class)
            ->extend($container);

        $this->assertContains('stub_user_metric', $userRegistry->getAvailableKeys());
        $this->assertContains('stub_community_metric', $communityRegistry->availableKeys());
    }

    #[Test]
    public function registers_explicit_and_fallback_template_variables_and_skips_disabled_extensions()
    {
        $container = $this->makeContainer(false);

        (new Rewind())
            ->userMetric(StubUserMetric::class)
            ->userMetric(StubOptionalUserMetric::class)
            ->communityMetric(StubCommunityMetric::class)
            ->templateVariable("\$metrics['stub_user_metric']['count']", 'Stub user count', TemplateVariableRegistry::GROUP_SOCIAL_CONTENT)
            ->extend($container);

        $groups = $container->make(TemplateVariableRegistry::class)->getGroups();

        $social = array_values(array_filter($groups, fn (array $g) => $g['key'] === TemplateVariableRegistry::GROUP_SOCIAL_CONTENT));
        $this->assertCount(1, $social);
        $this->assertSame([
            ['variable' => "\$metrics['stub_user_metric']['count']", 'description' => 'Stub user count'],
        ], $social[0]['variables']);

        $extensions = array_values(array_filter($groups, fn (array $g) => $g['key'] === TemplateVariableRegistry::GROUP_EXTENSIONS));
        $this->assertCount(1, $extensions);
        $this->assertSame([
            ['variable' => "\$metrics['stub_community_metric']", 'description' => 'Custom community metric'],
        ], $extensions[0]['variables']);
    }

    #[Test]
    public function throws_when_user_metric_class_does_not_implement_contract()
    {
        $container = $this->makeContainer();

        (new Rewind())
            ->userMetric(stdClass::class)
            ->extend($container);

        $this->expectException(InvalidArgumentException::class);
        $container->make(MetricRegistry::class);
    }

    #[Test]
    public function throws_when_community_metric_class_does_not_implement_contract()
    {
        $container = $this->makeContainer();

        (new Rewind())
            ->communityMetric(stdClass::class)
            ->extend($container);

        $this->expectException(InvalidArgumentException::class);
        $container->make(CommunityMetricRegistry::class);
    }
}

class StubUserMetric implements RewindMetric
{
    public function key(): string
    {
        return 'stub_user_metric';
    }

    public function requiredExtension(): ?string
    {
        return null;
    }

    public function calculate(User $user, int $year): array
    {
        return ['count' => 3];
    }
}

class StubOptionalUserMetric implements RewindMetric
{
    public function key(): string
    {
        return 'stub_optional_metric';
    }

    public function requiredExtension(): ?string
    {
        return 'some-disabled-extension';
    }

    public function calculate(User $user, int $year): array
    {
        return ['count' => 1];
    }
}

class StubCommunityMetric implements CommunityMetric
{
    public function key(): string
    {
        return 'stub_community_metric';
    }

    public function requiredExtension(): ?string
    {
        return null;
    }

    public function calculate(int $year): array
    {
        return ['count' => 7];
    }
}
