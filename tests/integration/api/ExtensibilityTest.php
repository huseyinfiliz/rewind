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

use Flarum\Testing\integration\RetrievesAuthorizedUsers;
use Flarum\Testing\integration\TestCase;
use Flarum\User\User;
use HuseyinFiliz\Rewind\Community\CommunityMetric;
use HuseyinFiliz\Rewind\CommunitySnapshotGenerator;
use HuseyinFiliz\Rewind\Extend\Rewind;
use HuseyinFiliz\Rewind\Metric\RewindMetric;
use HuseyinFiliz\Rewind\UserSnapshotGenerator;
use PHPUnit\Framework\Attributes\Test;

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
                ->templateVariable("\$metrics['custom_user_points']['count']", 'Custom user points')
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
    public function third_party_metrics_are_generated_and_exposed_in_template_cheatsheet()
    {
        $container = $this->app()->getContainer();

        $userSnapshot = $container->make(UserSnapshotGenerator::class)->generate(User::findOrFail(2), 2025, true);
        $this->assertSame(['count' => 42], $userSnapshot->data['custom_user_points']);

        $communitySnapshot = $container->make(CommunitySnapshotGenerator::class)->generate(2025, true);
        $this->assertSame(['count' => 99], $communitySnapshot->data['custom_community_points']);

        $userResponse = $this->send($this->request('GET', '/api/rw-snaps/'.$userSnapshot->id, ['authenticatedAs' => 2]));
        $this->assertEquals(200, $userResponse->getStatusCode());
        $userJson = json_decode((string) $userResponse->getBody(), true);
        $this->assertSame(['count' => 42], $userJson['data']['attributes']['data']['custom_user_points']);

        $communityResponse = $this->send($this->request('GET', '/api/rw-community', [
            'authenticatedAs' => 2,
        ])->withQueryParams(['filter' => ['year' => 2025]]));
        $this->assertEquals(200, $communityResponse->getStatusCode());
        $communityJson = json_decode((string) $communityResponse->getBody(), true);
        $this->assertSame(['count' => 99], $communityJson['data'][0]['attributes']['data']['custom_community_points']);

        $templatesResponse = $this->send($this->request('GET', '/api/rewind-templates', ['authenticatedAs' => 1]));
        $this->assertEquals(200, $templatesResponse->getStatusCode());
        $templatesJson = json_decode((string) $templatesResponse->getBody(), true);

        $this->assertSame([
            [
                'key' => 'extensions',
                'title' => 'Extension Metrics',
                'icon' => 'fas fa-puzzle-piece',
                'variables' => [
                    ['variable' => "\$metrics['custom_user_points']['count']", 'description' => 'Custom user points'],
                    ['variable' => "\$metrics['custom_community_points']", 'description' => 'Custom community metric'],
                ],
            ],
        ], $templatesJson['customVariables']);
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
        return ['count' => 42];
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
