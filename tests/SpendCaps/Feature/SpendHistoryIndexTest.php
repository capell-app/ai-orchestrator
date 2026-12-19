<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

it('adds and removes the spend lookup index on the aliased history table', function (): void {
    $table = 'custom_ai_histories';
    $index = 'ai_generation_histories_spend_lookup';
    $aliasIndex = 'custom_ai_histories_spend_lookup';
    $originalIndex = Schema::hasIndex('ai_generation_histories', $index);
    Schema::create($table, static function (Blueprint $blueprint): void {
        $blueprint->id();
        $blueprint->timestamp('created_at');
        $blueprint->unsignedBigInteger('created_by_user_id');
    });
    config()->set('capell.database.table_aliases.ai_generation_histories', $table);
    $migration = require __DIR__ . '/../../../database/migrations/2026_11_11_000002_index_ai_generation_histories_for_spend.php';
    expect($migration)->toBeInstanceOf(Migration::class);

    try {
        $migration->up();
        $migration->up();
        expect(Schema::hasIndex($table, $aliasIndex))->toBeTrue()
            ->and(Schema::hasIndex('ai_generation_histories', $index))->toBe($originalIndex);
        $migration->down();
        $migration->down();
        expect(Schema::hasIndex($table, $aliasIndex))->toBeFalse()
            ->and(Schema::hasIndex('ai_generation_histories', $index))->toBe($originalIndex);
    } finally {
        Schema::dropIfExists($table);
    }
});
