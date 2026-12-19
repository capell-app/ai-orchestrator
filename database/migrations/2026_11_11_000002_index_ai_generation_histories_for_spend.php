<?php

declare(strict_types=1);

use Capell\Core\Support\TableName;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const string INDEX = 'ai_generation_histories_spend_lookup';

    public function up(): void
    {
        $tableName = TableName::resolve('ai_generation_histories');
        $indexName = TableName::namedIndex('ai_generation_histories', self::INDEX);
        if (! Schema::hasTable($tableName) || Schema::hasIndex($tableName, $indexName)) {
            return;
        }

        Schema::table($tableName, static function (Blueprint $table) use ($indexName): void {
            $table->index(['created_at', 'created_by_user_id'], $indexName);
        });
    }

    public function down(): void
    {
        $tableName = TableName::resolve('ai_generation_histories');
        $indexName = TableName::namedIndex('ai_generation_histories', self::INDEX);
        if (Schema::hasTable($tableName) && Schema::hasIndex($tableName, $indexName)) {
            Schema::table($tableName, static function (Blueprint $table) use ($indexName): void {
                $table->dropIndex($indexName);
            });
        }
    }
};
