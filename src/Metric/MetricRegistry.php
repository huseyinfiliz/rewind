<?php

namespace HuseyinFiliz\Rewind\Metric;

use Flarum\Extension\ExtensionManager;
use Flarum\User\User;
use Illuminate\Database\QueryException;
use InvalidArgumentException;
use Psr\Log\LoggerInterface;
use Throwable;

class MetricRegistry
{
    /** @var RewindMetric[] */
    protected array $metrics = [];

    /** @var array<string, true> */
    protected array $builtinKeys = [];

    /** @var array<string, true> */
    protected array $customKeys = [];

    public function __construct(
        protected ExtensionManager $extensions,
        protected ?LoggerInterface $logger = null,
    ) {
    }

    public function addMetric(RewindMetric $metric, bool $custom = false): void
    {
        $key = $metric->key();

        if (! preg_match('/^[a-z][a-z0-9_]*$/', $key)) {
            throw new InvalidArgumentException("Invalid Rewind metric key '{$key}'. Keys must match /^[a-z][a-z0-9_]*$/.");
        }

        if ($custom) {
            if (isset($this->builtinKeys[$key])) {
                throw new InvalidArgumentException("Metric key '{$key}' is reserved by a built-in Rewind metric.");
            }

            $this->customKeys[$key] = true;
        } else {
            $this->builtinKeys[$key] = true;
        }

        $this->metrics[$key] = $metric;
    }

    /** @return list<string> */
    public function getAvailableCustomKeys(): array
    {
        $keys = [];

        foreach (array_keys($this->customKeys) as $key) {
            $metric = $this->metrics[$key] ?? null;

            if (! $metric) {
                continue;
            }

            if ($metric->requiredExtension() && ! $this->extensions->isEnabled($metric->requiredExtension())) {
                continue;
            }

            $keys[] = $key;
        }

        return $keys;
    }

    public function compute(User $user, int $year): array
    {
        $result = [];

        foreach ($this->metrics as $metric) {
            if ($metric->requiredExtension() && ! $this->extensions->isEnabled($metric->requiredExtension())) {
                continue;
            }

            try {
                $result[$metric->key()] = $metric->calculate($user, $year);
            } catch (QueryException $e) {
                $this->logger?->error("Rewind metric query failed: {$metric->key()}", ['exception' => $e]);
                // Some optional ecosystem tables may not exist in every install/test environment.
                // Keep response shape stable for known keys expected by consumers/tests.
                $fallback = $this->fallbackForKey($metric->key());
                if ($fallback !== null) {
                    $result[$metric->key()] = $fallback;
                }
            } catch (Throwable $e) {
                $this->logger?->error("Rewind metric failed: {$metric->key()}", ['exception' => $e]);

                $fallback = $this->fallbackForKey($metric->key());
                if ($fallback !== null) {
                    $result[$metric->key()] = $fallback;
                }
            }
        }

        return $result;
    }

    protected function fallbackForKey(string $key): ?array
    {
        return match ($key) {
            'best_post' => [
                'post_id' => null,
                'discussion_id' => null,
                'discussion_title' => null,
                'metric_type' => null,
                'count' => 0,
                'excerpt' => null,
                'content_html' => null,
            ],
            'most_active_month' => [
                'months' => array_fill(1, 12, 0),
                'peak_month' => 0,
                'peak_count' => 0,
            ],
            'night_owl' => [
                'peak_hour' => null,
                'count' => 0,
                'is_night_owl' => false,
                'hour_counts' => array_fill(0, 24, 0),
            ],
            default => null,
        };
    }

    /** @return string[] */
    public function getAvailableKeys(): array
    {
        return array_keys($this->metrics);
    }
}
