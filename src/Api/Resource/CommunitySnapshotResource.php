<?php

namespace HuseyinFiliz\Rewind\Api\Resource;

use Carbon\Carbon;
use Flarum\Api\Context;
use Flarum\Api\Endpoint;
use Flarum\Api\Resource\AbstractDatabaseResource;
use Flarum\Api\Schema;
use Flarum\Api\Sort\SortColumn;
use Flarum\Settings\SettingsRepositoryInterface;
use HuseyinFiliz\Rewind\Community\CommunityMetricRegistry;
use HuseyinFiliz\Rewind\CommunitySnapshotGenerator;
use HuseyinFiliz\Rewind\Job\GenerateCommunitySnapshot;
use HuseyinFiliz\Rewind\Model\CommunitySnapshot;
use HuseyinFiliz\Rewind\RewindYear;
use Illuminate\Cache\RateLimiter;
use Illuminate\Contracts\Queue\Queue;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Queue\SyncQueue;
use Laminas\Diactoros\Response\JsonResponse;
use Tobyz\JsonApiServer\Context as BaseContext;

/**
 * @extends AbstractDatabaseResource<CommunitySnapshot>
 */
class CommunitySnapshotResource extends AbstractDatabaseResource
{
    public function __construct(
        protected CommunityMetricRegistry $metricRegistry,
        protected SettingsRepositoryInterface $settings,
        protected CommunitySnapshotGenerator $generator,
        protected RewindYear $years,
        protected Queue $queue,
        protected RateLimiter $limiter,
    ) {
    }

    public function type(): string
    {
        return 'rw-community';
    }

    public function model(): string
    {
        return CommunitySnapshot::class;
    }

    public function scope(Builder $query, BaseContext $context): void
    {
        /** @var Context $context */
        $actor = $context->getActor();

        if (! $actor->can('huseyinfiliz-rewind.moderate')) {
            $enabled = (bool) $this->settings->get('huseyinfiliz-rewind.enabled', false);

            if (! $enabled || ! $actor->can('huseyinfiliz-rewind.viewForum')) {
                $query->whereRaw('0 = 1');
            }
        }
    }

    public function endpoints(): array
    {
        return [
            Endpoint\Endpoint::make('ensure')
                ->route('POST', '/ensure')
                ->authenticated()
                ->action(function (Context $context) {
                    $actor = $context->getActor();
                    $actor->assertCan('huseyinfiliz-rewind.viewForum');
                    if (! $actor->is_email_confirmed || ! $this->settings->get('huseyinfiliz-rewind.enabled') || ! $this->settings->get('huseyinfiliz-rewind.automatic_community')) {
                        throw new \Flarum\User\Exception\PermissionDeniedException;
                    }
                    $body = $context->request->getParsedBody() ?: json_decode((string) $context->request->getBody(), true) ?: [];
                    $year = (int) ($body['year'] ?? $this->years->active());
                    if ($year !== $this->years->active() || $year > $this->years->previous() || $year < 2000) {
                        throw new \Flarum\Foundation\ValidationException(['year' => 'Automatic generation is limited to the active, completed year.']);
                    }

                    // Allow short bursts of polling without holding up completed recaps.
                    if ($this->limiter->hit('rewind:ensure:'.$actor->id, 2) > 4) {
                        if (CommunitySnapshot::where('year', $year)->exists()) {
                            $total = count($this->metricRegistry->availableKeys());

                            return ['ready' => true, 'completed' => $total, 'total' => $total, 'stepComplete' => true];
                        }

                        return ['ready' => false, 'busy' => true];
                    }

                    try {
                        return $this->generator->step($year);
                    } catch (\Flarum\Foundation\ValidationException $e) {
                        if (! isset($e->getAttributes()['rate_limit'])) {
                            throw $e;
                        }

                        return ['ready' => false, 'busy' => true];
                    }
                })
                ->response(fn (Context $context, array $progress) => new JsonResponse($progress, $progress['ready'] ? 200 : 202)),
            Endpoint\Endpoint::make('generate-steps')
                ->route('POST', '/generate-steps')
                ->authenticated()
                ->admin()
                ->action(function (Context $context) {
                    return null;
                })
                ->response(function (Context $context) {
                    $body = $context->request->getParsedBody() ?: json_decode((string) $context->request->getBody(), true) ?: [];
                    $year = (int) ($body['year'] ?? $this->years->active());
                    if ($year < 2000 || $year > $this->years->active()) {
                        throw new \Flarum\Foundation\ValidationException(['year' => 'Invalid recap year.']);
                    }
                    $this->generator->begin($year);

                    return new JsonResponse([
                        'steps' => $this->metricRegistry->availableKeys(),
                    ]);
                }),
            Endpoint\Show::make(),
            Endpoint\Index::make()
                ->paginate(10, 20)
                ->defaultSort('-year'),
            Endpoint\Endpoint::make('generate')
                ->route('POST', '/generate')
                ->authenticated()
                ->admin()
                ->action(function (Context $context) {
                    return $this->generate($context);
                })
                ->response(function (Context $context, CommunitySnapshot|int $snapshot) {
                    if (is_int($snapshot)) {
                        return new JsonResponse(['data' => null, 'meta' => ['queued' => true, 'year' => $snapshot]], 202);
                    }

                    return new JsonResponse(
                        [
                            'data' => [
                                'type' => 'rw-community',
                                'id' => (string) $snapshot->id,
                                'attributes' => [
                                    'year' => $snapshot->year,
                                    'data' => $snapshot->data,
                                    'generatedAt' => $snapshot->generated_at->toIso8601String(),
                                ],
                            ],
                        ],
                        201
                    );
                }),
            Endpoint\Endpoint::make('generate-step')
                ->route('POST', '/generate-step')
                ->authenticated()
                ->admin()
                ->action(function (Context $context) {
                    return $this->generateStep($context);
                })
                ->response(fn (Context $context, array $progress) => new JsonResponse(['data' => $progress])),
        ];
    }

    public function fields(): array
    {
        return [
            Schema\Integer::make('year'),
            Schema\Arr::make('data'),
            Schema\DateTime::make('generatedAt'),
        ];
    }

    public function sorts(): array
    {
        return [
            SortColumn::make('year'),
        ];
    }

    /** @return CommunitySnapshot|int The completed snapshot or the year queued for generation. */
    protected function generate(Context $context): CommunitySnapshot|int
    {
        $body = $context->request->getParsedBody() ?: json_decode((string) $context->request->getBody(), true) ?: [];
        $year = (int) ($body['year'] ?? $this->years->active());
        if ($year < 2000 || $year > $this->years->active()) {
            throw new \Flarum\Foundation\ValidationException(['year' => 'Invalid recap year.']);
        }

        // Rate limit: 1 regenerate per minute per year
        $existing = CommunitySnapshot::where('year', $year)->first();
        if ($existing && $existing->generated_at && $existing->generated_at->diffInSeconds(Carbon::now()) < 60) {
            throw new \Flarum\Foundation\ValidationException([
                'rate_limit' => 'Please wait at least 1 minute before regenerating.',
            ]);
        }

        $this->queue->push(new GenerateCommunitySnapshot($year));

        return $this->queue instanceof SyncQueue
            ? CommunitySnapshot::where('year', $year)->firstOrFail()
            : $year;
    }

    protected function generateStep(Context $context): array
    {
        $request = $context->request;
        $body = $request->getParsedBody();

        if (empty($body)) {
            $raw = (string) $request->getBody();
            $body = json_decode($raw, true) ?: [];
        }

        $step = $body['step'] ?? null;
        $activeYear = $this->years->active();
        $year = (int) ($body['year'] ?? $activeYear);

        if ($year < 2000 || $year > $activeYear) {
            throw new \Flarum\Foundation\ValidationException([
                'year' => 'Year must be between 2000 and '.$activeYear,
            ]);
        }

        if (! $step || ! is_string($step)) {
            throw new \Flarum\Foundation\ValidationException([
                'step' => 'A valid metric step key is required.',
            ]);
        }

        return $this->generator->step($year, $step, true);
    }
}
