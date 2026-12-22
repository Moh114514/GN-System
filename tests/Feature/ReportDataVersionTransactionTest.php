<?php

namespace Tests\Feature;

use App\Infrastructure\Reporting\ReportDataVersion;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Tests\TestCase;

final class ReportDataVersionTransactionTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Cache::forget(ReportDataVersion::CACHE_KEY);
    }

    protected function tearDown(): void
    {
        parent::tearDown();
    }

    public function test_bump_after_commit_waits_for_the_outer_transaction(): void
    {
        $base = ReportDataVersion::current();

        DB::transaction(function () use ($base): void {
            ReportDataVersion::bumpAfterCommit();
            $this->assertSame($base, ReportDataVersion::current());
        });

        $this->assertSame($base + 1, ReportDataVersion::current());
    }

    public function test_rollback_discards_the_pending_bump(): void
    {
        $base = ReportDataVersion::current();

        try {
            DB::transaction(function (): void {
                ReportDataVersion::bumpAfterCommit();
                throw new RuntimeException('force rollback');
            });
        } catch (RuntimeException $exception) {
            $this->assertSame('force rollback', $exception->getMessage());
        }

        $this->assertSame($base, ReportDataVersion::current());
    }

    public function test_nested_commit_defers_and_nested_rollback_discards_before_outer_commit(): void
    {
        $base = ReportDataVersion::current();

        DB::transaction(function () use ($base): void {
            try {
                DB::transaction(function (): void {
                    ReportDataVersion::bumpAfterCommit();
                    throw new RuntimeException('inner rollback');
                });
            } catch (RuntimeException $exception) {
                $this->assertSame('inner rollback', $exception->getMessage());
            }
            $this->assertSame($base, ReportDataVersion::current());

            DB::transaction(function (): void {
                ReportDataVersion::bumpAfterCommit();
            });
            // The savepoint committed, but the outermost transaction has not.
            $this->assertSame($base, ReportDataVersion::current());
        });

        $this->assertSame($base + 1, ReportDataVersion::current());
    }

    public function test_outer_rollback_discards_an_already_committed_savepoint_bump(): void
    {
        $base = ReportDataVersion::current();

        try {
            DB::transaction(function (): void {
                DB::transaction(function (): void {
                    ReportDataVersion::bumpAfterCommit();
                });
                throw new RuntimeException('outer rollback');
            });
        } catch (RuntimeException $exception) {
            $this->assertSame('outer rollback', $exception->getMessage());
        }

        $this->assertSame($base, ReportDataVersion::current());
    }

    public function test_redis_failure_during_after_commit_bump_does_not_break_the_commit(): void
    {
        Cache::shouldReceive('add')->andReturn(true);
        Cache::shouldReceive('increment')->andThrow(new RuntimeException('redis down'));
        Log::shouldReceive('warning')->once()->withArgs(
            static fn (string $message): bool => str_contains($message, 'bump failed'),
        );

        DB::transaction(function (): void {
            ReportDataVersion::bumpAfterCommit();
        });

        $this->assertSame(0, DB::transactionLevel());
    }

    public function test_redis_read_failure_falls_back_to_the_base_version(): void
    {
        Cache::shouldReceive('get')->andThrow(new RuntimeException('redis down'));
        Log::shouldReceive('warning')->once()->withArgs(
            static fn (string $message): bool => str_contains($message, 'read failed'),
        );

        $this->assertSame(1, ReportDataVersion::current());
    }
}
