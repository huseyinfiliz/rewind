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
use PHPUnit\Framework\Attributes\DataProvider;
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
    public function registers_user_and_community_metrics_on_registry_resolution(): void
    {
        $container = $this->makeContainer();

        (new Rewind())
            ->userMetric(StubUserMetric::class)
            ->communityMetric(StubCommunityMetric::class)
            ->extend($container);

        $userRegistry = $container->make(MetricRegistry::class);
        $communityRegistry = $container->make(CommunityMetricRegistry::class);

        $this->assertContains('stub_user_metric', $userRegistry->getAvailableKeys());
        $this->assertContains('stub_user_metric', $userRegistry->getAvailableCustomKeys());
        $this->assertContains('stub_community_metric', $communityRegistry->availableKeys());
        $this->assertContains('stub_community_metric', $communityRegistry->getAvailableCustomKeys());
        $this->assertSame(['count' => 7], $communityRegistry->computeOne('stub_community_metric', 2025));
    }

    #[Test]
    public function registers_metrics_when_registries_are_already_resolved(): void
    {
        $container = $this->makeContainer();

        $userRegistry = $container->make(MetricRegistry::class);
        $communityRegistry = $container->make(CommunityMetricRegistry::class);

        (new Rewind())
            ->userMetric(StubUserMetric::class)
            ->communityMetric(StubCommunityMetric::class)
            ->extend($container);

        $this->assertContains('stub_user_metric', $userRegistry->getAvailableCustomKeys());
        $this->assertContains('stub_community_metric', $communityRegistry->getAvailableCustomKeys());
    }

    #[Test]
    public function does_not_double_instantiate_metrics_when_resolving_template_variables(): void
    {
        $container = $this->makeContainer();
        CountingStubUserMetric::$instances = 0;

        (new Rewind())
            ->userMetric(CountingStubUserMetric::class)
            ->extend($container);

        $container->make(MetricRegistry::class);
        $this->assertSame(1, CountingStubUserMetric::$instances);

        $groups = $container->make(TemplateVariableRegistry::class)->getGroups();
        $this->assertSame(1, CountingStubUserMetric::$instances);
        $this->assertSame("\$metrics['counting_user_metric']", $groups[0]['variables'][0]['variable']);
    }

    #[Test]
    public function skips_disabled_optional_custom_metrics_and_keeps_same_key_across_scopes(): void
    {
        $container = $this->makeContainer(false);

        (new Rewind())
            ->userMetric(SharedKeyUserMetric::class)
            ->userMetric(StubOptionalUserMetric::class)
            ->communityMetric(SharedKeyCommunityMetric::class)
            ->templateVariable("\$metrics['shared_key']['user_value']", 'User shared metric', TemplateVariableRegistry::GROUP_USER_ACTIVITY)
            ->extend($container);

        $groups = $container->make(TemplateVariableRegistry::class)->getGroups();

        $userActivity = array_values(array_filter($groups, fn (array $g) => $g['key'] === TemplateVariableRegistry::GROUP_USER_ACTIVITY));
        $this->assertCount(1, $userActivity);
        $this->assertNull($userActivity[0]['title']);
        $this->assertSame([
            ['variable' => "\$metrics['shared_key']['user_value']", 'description' => 'User shared metric'],
        ], $userActivity[0]['variables']);

        $extensions = array_values(array_filter($groups, fn (array $g) => $g['key'] === TemplateVariableRegistry::GROUP_EXTENSIONS));
        $this->assertCount(1, $extensions);
        $this->assertNull($extensions[0]['title']);
        $this->assertSame([
            ['variable' => "\$metrics['shared_key']", 'description' => null, 'scope' => 'community'],
        ], $extensions[0]['variables']);
    }

    #[Test]
    public function nested_key_documentation_does_not_suppress_unrelated_top_level_metric(): void
    {
        $container = $this->makeContainer();

        (new Rewind())
            ->userMetric(BarUserMetric::class)
            ->templateVariable("\$metrics['foo']['bar']", 'Nested bar field on foo', TemplateVariableRegistry::GROUP_USER_ACTIVITY)
            ->extend($container);

        $groups = $container->make(TemplateVariableRegistry::class)->getGroups();
        $extensions = array_values(array_filter($groups, fn (array $g) => $g['key'] === TemplateVariableRegistry::GROUP_EXTENSIONS));

        $this->assertCount(1, $extensions);
        $this->assertSame([
            ['variable' => "\$metrics['bar']", 'description' => null, 'scope' => 'user'],
        ], $extensions[0]['variables']);
    }

    #[Test]
    public function sanitizes_custom_variable_group_icons_and_deduplicates_variables(): void
    {
        $container = $this->makeContainer();

        (new Rewind())
            ->templateVariableGroup('acme_ext', 'Acme Stats', 'fas fa-star" onclick="alert(1)')
            ->templateVariable("\$metrics['acme']['score']", 'Initial', 'acme_ext')
            ->templateVariable("\$metrics['acme']['score']", 'Updated', 'acme_ext')
            ->extend($container);

        $groups = $container->make(TemplateVariableRegistry::class)->getGroups();
        $this->assertSame([
            [
                'key' => 'acme_ext',
                'title' => 'Acme Stats',
                'icon' => 'fas fa-puzzle-piece',
                'variables' => [
                    ['variable' => "\$metrics['acme']['score']", 'description' => 'Updated'],
                ],
            ],
        ], $groups);
    }

    public static function invalidMetricKeys(): array
    {
        return [
            'internal prefix' => ['_internal'],
            'hyphenated' => ['bad-key'],
            'single quote' => ["bad'key"],
            'uppercase start' => ['BadKey'],
        ];
    }

    #[Test]
    #[DataProvider('invalidMetricKeys')]
    public function rejects_invalid_metric_keys(string $key): void
    {
        $container = $this->makeContainer();
        $registry = $container->make(MetricRegistry::class);

        $metric = new DynamicKeyUserMetric($key);

        $this->expectException(InvalidArgumentException::class);
        $registry->addMetric($metric, true);
    }

    #[Test]
    public function prevents_custom_metrics_from_overwriting_builtin_keys(): void
    {
        $container = $this->makeContainer();

        $userRegistry = $container->make(MetricRegistry::class);
        $userRegistry->addMetric(new DynamicKeyUserMetric('post_count'));

        try {
            $userRegistry->addMetric(new DynamicKeyUserMetric('post_count'), true);
            $this->fail('Expected InvalidArgumentException when overriding built-in user metric.');
        } catch (InvalidArgumentException) {
            $this->addToAssertionCount(1);
        }

        $communityRegistry = $container->make(CommunityMetricRegistry::class);
        $communityRegistry->addMetric(new DynamicKeyCommunityMetric('total_posts'));

        $this->expectException(InvalidArgumentException::class);
        $communityRegistry->addMetric(new DynamicKeyCommunityMetric('total_posts'), true);
    }

    #[Test]
    public function throws_when_user_metric_class_does_not_implement_contract(): void
    {
        $container = $this->makeContainer();

        (new Rewind())
            ->userMetric(stdClass::class)
            ->extend($container);

        $this->expectException(InvalidArgumentException::class);
        $container->make(MetricRegistry::class);
    }

    #[Test]
    public function throws_when_community_metric_class_does_not_implement_contract(): void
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

class CountingStubUserMetric implements RewindMetric
{
    public static int $instances = 0;

    public function __construct()
    {
        self::$instances++;
    }

    public function key(): string
    {
        return 'counting_user_metric';
    }

    public function requiredExtension(): ?string
    {
        return null;
    }

    public function calculate(User $user, int $year): array
    {
        return ['count' => 1];
    }
}

class SharedKeyUserMetric implements RewindMetric
{
    public function key(): string
    {
        return 'shared_key';
    }

    public function requiredExtension(): ?string
    {
        return null;
    }

    public function calculate(User $user, int $year): array
    {
        return ['user_value' => 5];
    }
}

class SharedKeyCommunityMetric implements CommunityMetric
{
    public function key(): string
    {
        return 'shared_key';
    }

    public function requiredExtension(): ?string
    {
        return null;
    }

    public function calculate(int $year): array
    {
        return ['community_value' => 10];
    }
}

class BarUserMetric implements RewindMetric
{
    public function key(): string
    {
        return 'bar';
    }

    public function requiredExtension(): ?string
    {
        return null;
    }

    public function calculate(User $user, int $year): array
    {
        return ['count' => 2];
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

class DynamicKeyUserMetric implements RewindMetric
{
    public function __construct(
        private string $metricKey,
    ) {
    }

    public function key(): string
    {
        return $this->metricKey;
    }

    public function requiredExtension(): ?string
    {
        return null;
    }

    public function calculate(User $user, int $year): array
    {
        return ['count' => 1];
    }
}

class DynamicKeyCommunityMetric implements CommunityMetric
{
    public function __construct(
        private string $metricKey,
    ) {
    }

    public function key(): string
    {
        return $this->metricKey;
    }

    public function requiredExtension(): ?string
    {
        return null;
    }

    public function calculate(int $year): array
    {
        return ['count' => 1];
    }
}
