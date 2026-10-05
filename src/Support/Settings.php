<?php

declare(strict_types=1);

namespace Inventoros\Plugins\CycleCounts\Support;

use Inventoros\Plugins\CycleCounts\Models\Setting;

/**
 * Per-organization defaults for new counts, stored in the plugin's own table
 * so uninstalling the plugin removes them with the table. Each count copies
 * them when it is created, so changing a default never changes a count that
 * is already running.
 */
final class Settings
{
    /**
     * Every setting and its default. Unknown keys are never stored.
     *
     * tolerance_percent: a count further than this from the expected
     *   quantity (as a percentage of it) asks for a recount.
     * tolerance_value: ... or worth more than this (|difference| x unit
     *   cost, core's adjustment value); null turns the value test off.
     * require_second_counter: a recount must be done by someone else.
     * max_recounts: recounts per line before it goes to review anyway.
     * blind_by_default: new counts hide expected quantities from counters.
     *
     * @var array<string, mixed>
     */
    public const DEFAULTS = [
        'tolerance_percent' => 5,
        'tolerance_value' => null,
        'require_second_counter' => true,
        'max_recounts' => 1,
        'blind_by_default' => true,
    ];

    private function __construct(private readonly int $organizationId) {}

    public static function for(int $organizationId): self
    {
        return new self($organizationId);
    }

    public function get(string $key): mixed
    {
        if (! array_key_exists($key, self::DEFAULTS)) {
            throw new \InvalidArgumentException("Unknown Basic Cycle Counts setting \"{$key}\".");
        }

        return $this->all()[$key];
    }

    /**
     * @return array<string, mixed>
     */
    public function all(): array
    {
        $stored = Setting::query()
            ->where('organization_id', $this->organizationId)
            ->get()
            ->mapWithKeys(fn (Setting $row) => [$row->key => $row->value])
            ->all();

        return array_merge(self::DEFAULTS, array_intersect_key($stored, self::DEFAULTS));
    }

    /**
     * @param  array<string, mixed>  $values
     */
    public function put(array $values): void
    {
        foreach (array_intersect_key($values, self::DEFAULTS) as $key => $value) {
            Setting::query()->updateOrCreate(
                ['organization_id' => $this->organizationId, 'key' => $key],
                ['value' => $value],
            );
        }
    }
}
