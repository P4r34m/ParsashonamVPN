<?php

namespace Tests\Feature;

use Illuminate\Cache\RateLimiter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

class SqliteRateLimitStoreTest extends TestCase
{
    use RefreshDatabase;

    public function test_database_limiter_continues_existing_counters_and_keeps_expiry(): void
    {
        $old = new RateLimiter(Cache::store('database'));
        $new = new RateLimiter(Cache::store('database_limiter'));
        $this->assertSame(1, $old->hit('shared', 20));
        $this->assertSame(2, $new->hit('shared', 20));
        $this->assertTrue($old->tooManyAttempts('shared', 2));
        $this->travel(21)->seconds();
        $this->assertSame(1, $new->hit('shared', 20));
    }
}
