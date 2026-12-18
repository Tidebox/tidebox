<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * An e-mail address names one account whatever its case: unique index on
 * lower(email) (an expression index; PostgreSQL and SQLite share the
 * syntax). The app stores addresses lowercase from now on, and sign-in
 * lowercases what is typed (fortify.lowercase_usernames).
 *
 * Before the index is created:
 *  - two accounts whose addresses differ only in case stop the migration
 *    with the account ids to fix (change one address in Settings > Profile
 *    of that account, or with an UPDATE of users.email, then migrate
 *    again). Nothing is merged;
 *  - the other addresses are lowercased. That cannot collide once the
 *    check above passed. down() keeps them lowercase (they sign in the
 *    same way).
 */
return new class extends Migration
{
    private const INDEX = 'users_email_lower_unique';

    public function up(): void
    {
        $clashes = DB::table('users')
            ->selectRaw('lower(email) as address')
            ->groupByRaw('lower(email)')
            ->havingRaw('count(*) > 1')
            ->pluck('address');

        if ($clashes->isNotEmpty()) {
            $groups = $clashes->map(fn (string $address): string => 'accounts '.DB::table('users')
                ->whereRaw('lower(email) = ?', [$address])
                ->orderBy('id')
                ->pluck('id')
                ->implode(', '));

            throw new RuntimeException(
                'Some accounts have e-mail addresses that differ only in upper and lower case ('
                .$groups->implode('; ')
                .'). Give each of them a different address (Settings > Profile of that account, or an UPDATE of users.email), then run the migration again. Nothing was changed.'
            );
        }

        DB::table('users')
            ->whereRaw('email <> lower(email)')
            ->update(['email' => DB::raw('lower(email)')]);

        $driver = DB::connection()->getDriverName();

        if (in_array($driver, ['pgsql', 'sqlite'], true)) {
            DB::statement('CREATE UNIQUE INDEX '.self::INDEX.' ON users (lower(email))');
        } else {
            // MySQL 8 / MariaDB: a functional key part needs its own parentheses.
            DB::statement('CREATE UNIQUE INDEX '.self::INDEX.' ON users ((lower(email)))');
        }
    }

    public function down(): void
    {
        $driver = DB::connection()->getDriverName();

        if (in_array($driver, ['pgsql', 'sqlite'], true)) {
            DB::statement('DROP INDEX IF EXISTS '.self::INDEX);
        } else {
            DB::statement('DROP INDEX '.self::INDEX.' ON users');
        }
    }
};
