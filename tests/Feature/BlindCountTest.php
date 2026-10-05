<?php

declare(strict_types=1);

namespace Inventoros\Plugins\CycleCounts\Tests\Feature;

use Inventoros\Plugins\CycleCounts\Tests\Concerns\CountWorld;
use Inventoros\Plugins\CycleCounts\Tests\TestCase;
use Laravel\Sanctum\Sanctum;

/**
 * The bolt's bins hold 51137 and 22781 (73918 in total) and the nut's 64093:
 * numbers that appear nowhere else, so finding one in a counter's response
 * means an expected quantity (or a stock figure that gives it away) leaked.
 */
final class BlindCountTest extends TestCase
{
    use CountWorld;

    private const SECRETS = ['51137', '22781', '73918', '64093'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpWorld();
    }

    private function assertNoSecrets(string $content, string $where): void
    {
        foreach (self::SECRETS as $secret) {
            $this->assertStringNotContainsString($secret, $content, "{$where} leaked {$secret}");
        }
    }

    public function test_the_counting_page_props_never_carry_expected_quantities(): void
    {
        $count = $this->skuCount([$this->bolt, $this->nut], ['blind' => true]);

        $this->app['auth']->forgetGuards();
        $response = $this->actingAs($this->counter)->get("/cycle-counting/counts/{$count->id}/count")->assertOk();

        $page = $response->viewData('page');
        $this->assertSame('Plugin::cycle-counts/Count', $page['component']);
        $this->assertCount(3, $page['props']['lines']);
        foreach ($page['props']['lines'] as $line) {
            $this->assertArrayNotHasKey('expected', $line);
        }
        $this->assertNoSecrets(json_encode($page['props']), 'count page props');
    }

    public function test_the_printable_sheet_and_queue_never_carry_expected_quantities(): void
    {
        $count = $this->skuCount([$this->bolt, $this->nut], ['blind' => true]);

        $this->app['auth']->forgetGuards();
        $sheet = $this->actingAs($this->counter)->get("/cycle-counting/counts/{$count->id}/sheet")->assertOk();
        $this->assertNoSecrets(json_encode($sheet->viewData('page')['props']), 'sheet props');

        $this->app['auth']->forgetGuards();
        $queue = $this->actingAs($this->counter)->get('/cycle-counting')->assertOk();
        $this->assertNoSecrets(json_encode($queue->viewData('page')['props']), 'queue props');
    }

    public function test_entry_responses_never_carry_expected_quantities_even_off_tolerance(): void
    {
        $count = $this->skuCount([$this->bolt], ['blind' => true]);
        $lineA = $this->line($count, $this->bolt, $this->binA);
        $lineB = $this->line($count, $this->bolt, $this->binB);

        $within = $this->enter($this->counter, $count, $lineA, 51130)->assertOk();
        $this->assertNoSecrets($within->getContent(), 'entry response');

        $off = $this->enter($this->counter, $count, $lineB, 3)->assertOk();
        $this->assertNoSecrets($off->getContent(), 'off-tolerance entry response');
        $this->assertSame('done', $off->json('line.state'), 'the first counter is not told a recount was triggered');
    }

    public function test_the_api_never_carries_expected_quantities(): void
    {
        $count = $this->skuCount([$this->bolt, $this->nut], ['blind' => true]);
        $line = $this->line($count, $this->nut);

        Sanctum::actingAs($this->counter, ['cycle-counts.count']);

        $index = $this->getJson('/api/v1/plugins/cycle-counts/counts')->assertOk();
        $this->assertSame($count->id, $index->json('data.0.id'));
        $this->assertNoSecrets($index->getContent(), 'API index');

        $show = $this->getJson("/api/v1/plugins/cycle-counts/counts/{$count->id}")->assertOk();
        $this->assertCount(3, $show->json('data.lines'));
        $this->assertNoSecrets($show->getContent(), 'API show');

        $entry = $this->postJson("/api/v1/plugins/cycle-counts/counts/{$count->id}/lines/{$line->id}/entries", ['quantity' => 2, 'client_id' => 'api-1'])->assertCreated();
        $this->assertNoSecrets($entry->getContent(), 'API entry');
    }

    public function test_an_open_count_shows_expected_quantities_to_counters(): void
    {
        $count = $this->skuCount([$this->nut], ['blind' => false]);

        $this->app['auth']->forgetGuards();
        $props = $this->actingAs($this->counter)->get("/cycle-counting/counts/{$count->id}/count")->assertOk()->viewData('page')['props'];

        $this->assertSame(64093, $props['lines'][0]['expected']);
    }

    public function test_a_counter_cannot_open_the_review_page(): void
    {
        $count = $this->skuCount([$this->bolt], ['blind' => true]);

        $this->app['auth']->forgetGuards();
        $this->actingAs($this->counter)->get("/cycle-counting/counts/{$count->id}")->assertForbidden();
        $this->app['auth']->forgetGuards();
        $this->actingAs($this->counter)->get('/cycle-counting/history')->assertForbidden();

        $this->app['auth']->forgetGuards();
        $review = $this->actingAs($this->reviewer)->get("/cycle-counting/counts/{$count->id}")->assertOk();
        $this->assertStringContainsString('51137', json_encode($review->viewData('page')['props']), 'reviewers do see expected quantities');
    }
}
