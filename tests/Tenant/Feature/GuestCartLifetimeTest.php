<?php

use App\Services\Tenant\Storefront\GuestCartLifetime;
use Carbon\CarbonImmutable;
use Illuminate\Database\SQLiteConnection;
use Illuminate\Validation\ValidationException;

test('guest cart deadlines follow the selected number of days', function (): void {
    $life = new GuestCartLifetime;
    $activity = CarbonImmutable::parse('2026-12-24 12:00:00', 'Africa/Algiers');
    expect($life->deadline($activity, 2)->toDateTimeString())->toBe('2026-12-26 12:00:00')
        ->and($life->deadline($activity, 7)->toDateTimeString())->toBe('2026-12-31 12:00:00')
        ->and($life->deadline($activity, 30)->toDateTimeString())->toBe('2027-01-23 12:00:00')
        ->and($life->identityDeadline($activity, 60)->greaterThanOrEqualTo($life->deadline($activity, 60)))->toBeTrue();
    expect(fn () => $life->deadline($activity, 0))->toThrow(ValidationException::class);
    expect(fn () => $life->deadline($activity, 2147483647))->toThrow(ValidationException::class);
});

test('changing the shop duration adjusts only active carts', function (): void {
    if (! extension_loaded('pdo_sqlite')) {
        $this->markTestSkipped('SQLite is required for this isolated test.');
    }
    $db = new SQLiteConnection(new PDO('sqlite::memory:'));
    $db->statement('CREATE TABLE carts (id INTEGER PRIMARY KEY, visitor_id INTEGER, status INTEGER, last_activity_at TEXT, expires_at TEXT, updated_at TEXT)');
    $db->statement('CREATE TABLE visitors (id INTEGER PRIMARY KEY, expires_at TEXT, updated_at TEXT)');
    $now = now();
    foreach ([1, 2] as $id) {
        $db->table('visitors')->insert(['id' => $id, 'expires_at' => $now->copy()->addDay(), 'updated_at' => $now]);
    }
    $db->table('carts')->insert([
        ['id' => 1, 'visitor_id' => 1, 'status' => 1, 'last_activity_at' => $now->copy()->subDay(), 'expires_at' => $now->copy()->addDay(), 'updated_at' => $now],
        ['id' => 2, 'visitor_id' => 2, 'status' => 1, 'last_activity_at' => $now->copy()->subDays(3), 'expires_at' => $now->copy()->subDay(), 'updated_at' => $now],
    ]);
    (new GuestCartLifetime)->rebaseActiveCarts($db, 7);
    expect($db->table('carts')->where('id', 1)->value('expires_at'))->toBe($now->copy()->addDays(6)->toDateTimeString())
        ->and($db->table('carts')->where('id', 2)->value('expires_at'))->toBe($now->copy()->subDay()->toDateTimeString())
        ->and($db->table('visitors')->where('id', 1)->value('expires_at'))->toBe($now->copy()->addDays(6)->toDateTimeString());

    (new GuestCartLifetime)->rebaseActiveCarts($db, 1);
    expect($db->table('carts')->where('id', 1)->value('expires_at'))->toBe($now->toDateTimeString())
        ->and($db->table('carts')->where('id', 2)->value('expires_at'))->toBe($now->copy()->subDay()->toDateTimeString());
});
