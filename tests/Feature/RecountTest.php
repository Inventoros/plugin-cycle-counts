<?php

declare(strict_types=1);

namespace Inventoros\Plugins\CycleCounts\Tests\Feature;

use Inventoros\Plugins\CycleCounts\Models\CountEntry;
use Inventoros\Plugins\CycleCounts\Models\CountLine;
use Inventoros\Plugins\CycleCounts\Models\CycleCount;
use Inventoros\Plugins\CycleCounts\Models\Recount;
use Inventoros\Plugins\CycleCounts\Tests\Concerns\CountWorld;
use Inventoros\Plugins\CycleCounts\Tests\TestCase;

final class RecountTest extends TestCase
{
    use CountWorld;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpWorld();
    }

    public function test_a_count_outside_the_percent_tolerance_requests_a_recount(): void
    {
        $fired = [];
        add_action('cycle_counts_recount_requested', function ($line) use (&$fired) {
            $fired[] = $line->id;
        });

        $count = $this->skuCount([$this->nut], ['tolerance_percent' => 5]);
        $line = $this->line($count, $this->nut);

        $this->enter($this->counter, $count, $line, 60000)->assertOk(); // 6.4% short

        $line->refresh();
        $this->assertSame(CountLine::RECOUNT, $line->status);
        $this->assertSame(2, $line->round);
        $recount = Recount::sole();
        $this->assertSame(Recount::TRIGGER_TOLERANCE, $recount->trigger);
        $this->assertSame(-4093, $recount->variance);
        $this->assertSame('6.39', $recount->variance_percent);
        $this->assertSame([$line->id], $fired);
        $this->assertSame(CycleCount::COUNTING, $count->fresh()->status);
    }

    public function test_a_count_inside_the_tolerance_goes_straight_to_review(): void
    {
        $count = $this->skuCount([$this->nut], ['tolerance_percent' => 5]);
        $line = $this->line($count, $this->nut);

        $this->enter($this->counter, $count, $line, 62000)->assertOk(); // 3.3% short

        $this->assertSame(CountLine::COUNTED, $line->fresh()->status);
        $this->assertSame(0, Recount::count());
        $this->assertSame(CycleCount::REVIEW, $count->fresh()->status, 'the last line counted moves the count to review');
    }

    public function test_the_value_threshold_requests_a_recount_inside_the_percent(): void
    {
        // 10 short of 64093 is 0.02%, but 10 x 2.50 = 25.00 > 20.00.
        $count = $this->skuCount([$this->nut], ['tolerance_percent' => 5, 'tolerance_value' => 20]);
        $line = $this->line($count, $this->nut);

        $this->enter($this->counter, $count, $line, 64083)->assertOk();

        $this->assertSame(CountLine::RECOUNT, $line->fresh()->status);
        $this->assertSame('25.00', Recount::sole()->variance_value);
    }

    public function test_the_recount_needs_a_second_counter(): void
    {
        $count = $this->skuCount([$this->nut]);
        $line = $this->line($count, $this->nut);
        $this->enter($this->counter, $count, $line, 100)->assertOk();

        $this->enter($this->counter, $count, $line, 100)->assertForbidden()->assertJsonPath('error', 'forbidden');

        $this->enter($this->counter2, $count, $line, 64093)->assertOk();
        $line->refresh();
        $this->assertSame(CountLine::COUNTED, $line->status);
        $this->assertSame(64093, $line->counted_quantity, 'the latest count stands');
        $this->assertSame($this->counter->id, $line->first_counter_id);
        $this->assertSame($this->counter2->id, $line->last_counter_id);
        $this->assertSame(Recount::DONE, Recount::sole()->status);
        $this->assertSame([1, 2], CountEntry::where('line_id', $line->id)->orderBy('round')->pluck('round')->all());
    }

    public function test_without_the_second_counter_rule_the_same_person_may_recount(): void
    {
        $count = $this->skuCount([$this->nut], ['require_second_counter' => false]);
        $line = $this->line($count, $this->nut);

        $this->enter($this->counter, $count, $line, 100)->assertOk();
        $this->enter($this->counter, $count, $line, 64090)->assertOk();

        $this->assertSame(CountLine::COUNTED, $line->fresh()->status);
    }

    public function test_a_recount_that_repeats_the_first_count_confirms_it(): void
    {
        $count = $this->skuCount([$this->nut], ['max_recounts' => 3]);
        $line = $this->line($count, $this->nut);

        $this->enter($this->counter, $count, $line, 100)->assertOk();
        $this->enter($this->counter2, $count, $line, 100)->assertOk();

        $this->assertSame(CountLine::COUNTED, $line->fresh()->status, 'two people agree: no third round');
        $this->assertSame(1, Recount::count());
    }

    public function test_max_recounts_caps_the_rounds(): void
    {
        $third = $this->worker(['cycle-counts.count']);
        $count = $this->skuCount([$this->nut], ['max_recounts' => 2]);
        $line = $this->line($count, $this->nut);

        $this->enter($this->counter, $count, $line, 100)->assertOk();
        $this->enter($this->counter2, $count, $line, 200)->assertOk();
        $this->assertSame(CountLine::RECOUNT, $line->fresh()->status);
        $this->enter($third, $count, $line, 300)->assertOk();

        $line->refresh();
        $this->assertSame(CountLine::COUNTED, $line->status, 'out of recounts: goes to review as counted');
        $this->assertSame(3, $line->round);
        $this->assertSame(2, Recount::count());
    }

    public function test_zero_recounts_sends_everything_to_review(): void
    {
        $count = $this->skuCount([$this->nut], ['max_recounts' => 0]);
        $line = $this->line($count, $this->nut);

        $this->enter($this->counter, $count, $line, 1)->assertOk();

        $this->assertSame(CountLine::COUNTED, $line->fresh()->status);
        $this->assertSame(0, Recount::count());
    }

    public function test_a_reviewer_can_ask_for_a_recount_and_hand_it_to_someone(): void
    {
        $count = $this->skuCount([$this->nut]);
        $line = $this->line($count, $this->nut);
        $this->enter($this->counter, $count, $line, 64093)->assertOk();
        $this->assertSame(CycleCount::REVIEW, $count->fresh()->status);

        $this->act($this->counter, "/p/cycle-counts/actions/counts/{$count->id}/lines/{$line->id}/recount")->assertForbidden();
        $this->act($this->reviewer, "/p/cycle-counts/actions/counts/{$count->id}/lines/{$line->id}/recount", ['assigned_to' => $this->counter->id])
            ->assertStatus(422); // counted it already: a second counter is required
        $this->act($this->reviewer, "/p/cycle-counts/actions/counts/{$count->id}/lines/{$line->id}/recount", ['assigned_to' => $this->counter2->id])->assertOk();

        $this->assertSame(CycleCount::COUNTING, $count->fresh()->status);
        $recount = Recount::sole();
        $this->assertSame(Recount::TRIGGER_REVIEWER, $recount->trigger);
        $this->assertSame($this->reviewer->id, $recount->requested_by);

        $other = $this->worker(['cycle-counts.count']);
        $this->enter($other, $count, $line, 5)->assertForbidden();
        $this->enter($this->counter2, $count, $line, 64092)->assertOk();
        $this->assertSame(CycleCount::REVIEW, $count->fresh()->status);
    }

    public function test_a_manager_can_reassign_an_open_recount(): void
    {
        $count = $this->skuCount([$this->nut], ['assignee_user_id' => $this->counter->id]);
        $line = $this->line($count, $this->nut);
        $this->enter($this->counter, $count, $line, 1)->assertOk();

        // Assigned to counter alone, who may not recount: counter2 is not
        // on the count either, until the recount is given to them.
        $this->enter($this->counter2, $count, $line, 64093)->assertForbidden();

        $this->act($this->manager, "/p/cycle-counts/actions/counts/{$count->id}/lines/{$line->id}/recount/assign", ['assigned_to' => $this->counter2->id])->assertOk();
        $this->enter($this->counter2, $count, $line, 64093)->assertOk();
    }

    public function test_the_queue_shows_recounts_to_the_people_who_can_do_them(): void
    {
        $count = $this->skuCount([$this->nut]);
        $line = $this->line($count, $this->nut);
        $this->enter($this->counter, $count, $line, 1)->assertOk();

        $this->app['auth']->forgetGuards();
        $mine = $this->actingAs($this->counter)->get('/p/cycle-counts')->viewData('page')['props']['myCounts'];
        $this->assertSame([], $mine, 'the first counter has nothing left to do');

        $this->app['auth']->forgetGuards();
        $theirs = $this->actingAs($this->counter2)->get('/p/cycle-counts')->viewData('page')['props']['myCounts'];
        $this->assertSame(1, $theirs[0]['recounts']);
    }
}
