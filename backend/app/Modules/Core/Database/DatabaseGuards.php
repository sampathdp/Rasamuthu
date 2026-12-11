<?php

namespace App\Modules\Core\Database;

use Illuminate\Support\Facades\DB;

/**
 * MySQL-only integrity features (CHECK constraints and protective triggers).
 *
 * The production platform is MySQL 8.4 LTS, which enforces CHECK constraints and supports
 * triggers. These guards are a second line of defence behind the application services:
 * even a mistaken raw SQL statement cannot alter posted ledgers.
 */
final class DatabaseGuards
{
    public static function supported(): bool
    {
        return DB::connection()->getDriverName() === 'mysql';
    }

    public static function addCheck(string $table, string $name, string $expression): void
    {
        if (self::supported()) {
            DB::statement("ALTER TABLE `{$table}` ADD CONSTRAINT `{$name}` CHECK ({$expression})");
        }
    }

    public static function createTrigger(string $name, string $timing, string $event, string $table, string $body): void
    {
        if (! self::supported()) {
            return;
        }

        DB::unprepared("DROP TRIGGER IF EXISTS `{$name}`");
        DB::unprepared("CREATE TRIGGER `{$name}` {$timing} {$event} ON `{$table}` FOR EACH ROW BEGIN {$body} END");
    }

    public static function dropTrigger(string $name): void
    {
        if (self::supported()) {
            DB::unprepared("DROP TRIGGER IF EXISTS `{$name}`");
        }
    }

    /**
     * Trigger body that rejects any UPDATE or DELETE on an append-only table.
     */
    public static function appendOnlyBody(string $table): string
    {
        return "SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = '{$table} is append-only and cannot be modified';";
    }
}
