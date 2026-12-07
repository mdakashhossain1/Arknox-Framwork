<?php

namespace Tests\Feature;

use Arknox\Foundation\Testing\RefreshDatabase;
use Arknox\Session\DatabaseSessionHandler;
use Arknox\Support\Facades\DB;
use Tests\TestCase;

class DatabaseSessionHandlerTest extends TestCase
{
    use RefreshDatabase;

    public function test_an_unchanged_recent_session_is_not_rewritten(): void
    {
        $this->newHandler()->write('session-a', 'payload');

        $handler = $this->newHandler();
        $this->assertSame('payload', $handler->read('session-a'));

        $this->assertSame(0, $this->countWrites(fn () => $handler->write('session-a', 'payload')));
    }

    public function test_a_changed_session_is_written(): void
    {
        $this->newHandler()->write('session-b', 'old');

        $handler = $this->newHandler();
        $handler->read('session-b');

        $this->assertSame(1, $this->countWrites(fn () => $handler->write('session-b', 'new')));
        $this->assertSame('new', $this->newHandler()->read('session-b'));
    }

    public function test_a_stale_session_is_touched_even_when_unchanged(): void
    {
        $this->newHandler()->write('session-c', 'payload');
        DB::table('sessions')->where('id', 'session-c')->update(['last_activity' => time() - 3600]);

        $handler = $this->newHandler();
        $handler->read('session-c');

        $this->assertSame(1, $this->countWrites(fn () => $handler->write('session-c', 'payload')));
    }

    protected function newHandler(): DatabaseSessionHandler
    {
        return new DatabaseSessionHandler(DB::connection(), 'sessions', 120);
    }

    protected function countWrites(callable $callback): int
    {
        $writes = 0;
        DB::listen(function ($query) use (&$writes) {
            if (preg_match('/^\s*(update|insert)/i', $query->sql)) {
                $writes++;
            }
        });
        $callback();

        return $writes;
    }
}
