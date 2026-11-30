<?php

declare(strict_types=1);

namespace Inventoros\Plugins\CycleCounts\Tests\Feature;

use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\Grammars\SQLiteGrammar;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Inventoros\Plugins\CycleCounts\Services\CountingService;
use Inventoros\Plugins\CycleCounts\Services\ReviewService;
use Inventoros\Plugins\CycleCounts\Tests\Concerns\CountWorld;
use Inventoros\Plugins\CycleCounts\Tests\TestCase;

/**
 * On MySQL the first plain read of a transaction fixes what every later plain
 * read sees. Counting and approving therefore lock the products before they
 * read anything without a lock: a plain read first would show the bins as
 * they were before a sale that committed while waiting for the lock.
 *
 * Two connections racing cannot be tested here (SQLite has no row locks), so
 * this checks the order of the statements.
 */
final class LockOrderTest extends TestCase
{
    use CountWorld;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpWorld();

        // SQLite leaves out the lock clause; write it as a comment.
        if (DB::connection()->getDriverName() === 'sqlite') {
            DB::connection()->setQueryGrammar(new class(DB::connection()) extends SQLiteGrammar
            {
                protected function compileLock(Builder $query, $value)
                {
                    return $value ? '/* for update */' : '';
                }
            });
        }
    }

    /**
     * @return array<int, string> the statements from the start of the transaction up to the lock on the products
     */
    private function untilProductsAreLocked(callable $action): array
    {
        $recording = false;
        $done = false;
        $statements = [];
        Event::listen(TransactionBeginning::class, function () use (&$recording) {
            $recording = true;
        });
        DB::listen(function (QueryExecuted $query) use (&$recording, &$done, &$statements) {
            if (! $recording || $done) {
                return;
            }
            $statements[] = $query->sql;
            $done = preg_match('/from [`"]?products[`"]? .*for update/i', $query->sql) === 1;
        });

        $action();

        $this->assertTrue($done, 'the products were locked');

        return $statements;
    }

    /**
     * @param  array<int, string>  $statements
     */
    private function assertNoPlainRead(array $statements): void
    {
        foreach ($statements as $sql) {
            if (preg_match('/^\s*select/i', $sql) === 1) {
                $this->assertStringContainsStringIgnoringCase('for update', $sql, 'read before the products are locked');
            }
        }
    }

    public function test_counting_locks_the_product_before_it_reads_anything_else(): void
    {
        $count = $this->skuCount([$this->nut], ['max_recounts' => 0]);
        $line = $this->line($count, $this->nut);
        $this->actingAs($this->counter);

        $this->assertNoPlainRead($this->untilProductsAreLocked(
            fn () => app(CountingService::class)->submit($this->counter, $count, $line->id, 64000, 'c1'),
        ));
    }

    public function test_approving_locks_the_products_before_it_reads_anything_else(): void
    {
        $count = $this->skuCount([$this->nut, $this->bolt], ['max_recounts' => 0]);
        $this->countAll($count, [$this->line($count, $this->nut)->id => 64000]);
        $this->giveReasons($count);
        $this->submit($count)->assertOk();
        $this->app['auth']->forgetGuards();
        $this->actingAs($this->approver);

        $this->assertNoPlainRead($this->untilProductsAreLocked(
            fn () => app(ReviewService::class)->approve($this->approver, $count->fresh()),
        ));
        $this->assertSame(64000, (int) $this->nut->fresh()->stock);
    }
}
