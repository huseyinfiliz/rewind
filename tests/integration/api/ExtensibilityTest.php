<?php

/*
 * This file is part of huseyinfiliz/rewind.
 *
 * Copyright (c) 2026 Hüseyin Filiz.
 *
 * For the full copyright and license information, please view the LICENSE.md
 * file that was distributed with this source code.
 */

namespace HuseyinFiliz\Rewind\Tests\integration\api;

use Carbon\Carbon;
use Flarum\Testing\integration\RetrievesAuthorizedUsers;
use Flarum\Testing\integration\TestCase;
use Flarum\User\User;
use HuseyinFiliz\Rewind\Community\CommunityMetric;
use HuseyinFiliz\Rewind\CommunitySnapshotGenerator;
use HuseyinFiliz\Rewind\Extend\Rewind;
use HuseyinFiliz\Rewind\Metric\RewindMetric;
use HuseyinFiliz\Rewind\Model\RewindSnapshot;
use HuseyinFiliz\Rewind\UserSnapshotGenerator;
use PHPUnit\Framework\Attributes\Test;
use RuntimeException;

class ExtensibilityTest extends TestCase
{
    use RetrievesAuthorizedUsers;

    protected function setUp(): void
    {
        parent::setUp();

        $this->extension('huseyinfiliz-rewind');
        $this->extend(
            (new Rewind())
                ->userMetric(CustomUserTestMetric::class)
                ->communityMetric(CustomCommunityTestMetric::class)
                ->communityMetric(FailingCustomCommunityTestMetric::class)
                ->templateVariable("\$metrics['custom_user_points']['score']", 'Custom user score')
        );

        $this->setting('huseyinfiliz-rewind.enabled', true);
        $this->setting('huseyinfiliz-rewind.active_year', 2025);
        $this->setting('huseyinfiliz-rewind.automatic_year', false);

        $this->prepareDatabase([
            'users' => [
                $this->normalUser(),
            ],
            'group_permission' => [
                ['group_id' => 3, 'permission' => 'huseyinfiliz-rewind.viewForum'],
            ],
        ]);
    }

    #[Test]
    public function third_party_metrics_are_generated_isolated_and_exposed_in_cheatsheet(): void
    {
        $container = $this->app()->getContainer();

        $userSnapshot = $container->make(UserSnapshotGenerator::class)->generate(User::findOrFail(2), 2025, true);
        $this->assertSame(['score' => 500], $userSnapshot->data['custom_user_points']);

        $communitySnapshot = $container->make(CommunitySnapshotGenerator::class)->generate(2025, true);
        $this->assertSame(['count' => 99], $communitySnapshot->data['custom_community_points']);
        $this->assertSame([], $communitySnapshot->data['failing_custom_community_metric']);

        $userResponse = $this->send($this->request('GET', '/api/rw-snaps/'.$userSnapshot->id, ['authenticatedAs' => 2]));
        $this->assertSame(200, $userResponse->getStatusCode());
        $userJson = json_decode((string) $userResponse->getBody(), true);
        $this->assertSame(['score' => 500], $userJson['data']['attributes']['data']['custom_user_points']);

        $communityResponse = $this->send($this->request('GET', '/api/rw-community', [
            'authenticatedAs' => 2,
        ])->withQueryParams(['filter' => ['year' => 2025]]));
        $this->assertSame(200, $communityResponse->getStatusCode());
        $communityJson = json_decode((string) $communityResponse->getBody(), true);
        $this->assertSame(['count' => 99], $communityJson['data'][0]['attributes']['data']['custom_community_points']);

        $templatesResponse = $this->send($this->request('GET', '/api/rewind-templates', ['authenticatedAs' => 1]));
        $this->assertSame(200, $templatesResponse->getStatusCode());
        $templatesJson = json_decode((string) $templatesResponse->getBody(), true);

        $this->assertSame([
            [
                'key' => 'extensions',
                'title' => null,
                'icon' => 'fas fa-puzzle-piece',
                'variables' => [
                    ['variable' => "\$metrics['custom_user_points']['score']", 'description' => 'Custom user score'],
                    ['variable' => "\$metrics['custom_community_points']", 'description' => null, 'scope' => 'community'],
                    ['variable' => "\$metrics['failing_custom_community_metric']", 'description' => null, 'scope' => 'community'],
                ],
            ],
        ], $templatesJson['customVariables']);
    }

    #[Test]
    public function isEmpty_handles_custom_metrics_differently_for_slideshow_and_blade_modes(): void
    {
        $this->setting('huseyinfiliz-rewind.year_render_modes', json_encode(['2025' => 'blade']));

        $this->app();

        $slideshowSnapshot = RewindSnapshot::create([
            'user_id' => 2,
            'year' => 2024,
            'data' => [
                'post_count' => ['count' => 0],
                'custom_user_points' => ['score' => 500],
            ],
            'is_public' => true,
            'generated_at' => Carbon::now(),
        ]);

        $bladeSnapshot = RewindSnapshot::create([
            'user_id' => 2,
            'year' => 2025,
            'data' => [
                'post_count' => ['count' => 0],
                'custom_user_points' => ['score' => 500],
            ],
            'is_public' => true,
            'generated_at' => Carbon::now(),
        ]);

        $slideshowResponse = $this->send($this->request('GET', '/api/rw-snaps/'.$slideshowSnapshot->id, ['authenticatedAs' => 2]));
        $this->assertSame(200, $slideshowResponse->getStatusCode());
        $slideshowJson = json_decode((string) $slideshowResponse->getBody(), true);
        $this->assertTrue($slideshowJson['data']['attributes']['isEmpty']);

        $bladeResponse = $this->send($this->request('GET', '/api/rw-snaps/'.$bladeSnapshot->id, ['authenticatedAs' => 2]));
        $this->assertSame(200, $bladeResponse->getStatusCode());
        $bladeJson = json_decode((string) $bladeResponse->getBody(), true);
        $this->assertFalse($bladeJson['data']['attributes']['isEmpty']);
    }
}

class CustomUserTestMetric implements RewindMetric
{
    public function key(): string
    {
        return 'custom_user_points';
    }

    public function requiredExtension(): ?string
    {
        return null;
    }

    public function calculate(User $user, int $year): array
    {
        return ['score' => 500];
    }
}

class CustomCommunityTestMetric implements CommunityMetric
{
    public function key(): string
    {
        return 'custom_community_points';
    }

    public function requiredExtension(): ?string
    {
        return null;
    }

    public function calculate(int $year): array
    {
        return ['count' => 99];
    }
}

class FailingCustomCommunityTestMetric implements CommunityMetric
{
    public function key(): string
    {
        return 'failing_custom_community_metric';
    }

    public function requiredExtension(): ?string
    {
        return null;
    }

    public function calculate(int $year): array
    {
        throw new RuntimeException('Simulated third-party metric failure');
    }
}
