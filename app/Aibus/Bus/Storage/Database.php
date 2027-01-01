<?php

declare(strict_types=1);

namespace App\Aibus\Bus\Storage;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The one SQLite database in the home folder (`aibus.sqlite`, mode 0600). Only the server opens it. The schema is
 * kept here as numbered steps instead of migration files, because Laravel's migrator cannot list files inside a PHAR.
 */
final class Database
{
    public const string FILE = 'aibus.sqlite';

    public static function path(): string
    {
        return rtrim((string) config('aibus.home'), DIRECTORY_SEPARATOR).DIRECTORY_SEPARATOR.self::FILE;
    }

    /**
     * Point the connection at the home folder's database, create it when it is missing and bring its schema up to
     * date.
     */
    public static function open(): void
    {
        $path = self::path();
        $folder = dirname($path);
        if (! is_dir($folder)) {
            mkdir($folder, 0700, true);
        }
        if (! is_file($path)) {
            $old = umask(0077);
            touch($path);
            umask($old);
        }
        @chmod($path, 0600);

        config(['database.connections.aibus.database' => $path]);
        DB::purge('aibus');

        self::migrate();
    }

    /**
     * The schema step the database is at (only the server asks this).
     */
    public static function step(): int
    {
        return (int) DB::connection('aibus')->table('schema_steps')->max('step');
    }

    /**
     * The newest schema step this version of aibus knows.
     */
    public static function latestStep(): int
    {
        return max(0, ...array_keys(self::steps()));
    }

    public static function migrate(): void
    {
        $schema = Schema::connection('aibus');

        if (! $schema->hasTable('schema_steps')) {
            $schema->create('schema_steps', function (Blueprint $table) {
                $table->unsignedInteger('step')->primary();
            });
        }

        $done = DB::connection('aibus')->table('schema_steps')->pluck('step')->all();

        foreach (self::steps() as $step => $run) {
            if (in_array($step, $done, false)) {
                continue;
            }
            DB::connection('aibus')->transaction(function () use ($run, $step) {
                $run();
                DB::connection('aibus')->table('schema_steps')->insert(['step' => $step]);
            });
        }
    }

    /**
     * @return array<int, callable(): void>
     */
    private static function steps(): array
    {
        $schema = fn () => Schema::connection('aibus');

        return [
            1 => function () use ($schema) {
                $schema()->create('buses', function (Blueprint $table) {
                    $table->string('name')->primary();
                    $table->boolean('is_default')->default(false);
                    $table->string('remote')->nullable();
                    $table->text('settings')->nullable();
                    $table->timestamp('created_at');
                });

                $schema()->create('events', function (Blueprint $table) {
                    $table->id();
                    $table->string('bus')->index();
                    $table->string('item_id')->nullable();
                    $table->string('type');
                    $table->string('writer');
                    $table->string('addressed_to')->nullable();
                    $table->text('text');
                    $table->string('remote_state')->nullable();
                    $table->timestamp('created_at');
                    $table->index(['bus', 'item_id']);
                });

                $schema()->create('items', function (Blueprint $table) {
                    $table->string('bus');
                    $table->string('id');
                    $table->string('type');
                    $table->string('state');
                    $table->string('poster');
                    $table->string('addressed_to')->nullable();
                    $table->string('holder')->nullable();
                    $table->string('project')->nullable();
                    $table->string('tldr');
                    $table->unsignedInteger('depth')->default(0);
                    $table->unsignedBigInteger('last_event');
                    $table->timestamp('created_at');
                    $table->timestamp('updated_at');
                    $table->timestamp('finished_at')->nullable();
                    $table->primary(['bus', 'id']);
                });

                $schema()->create('agent_bus', function (Blueprint $table) {
                    $table->string('agent');
                    $table->string('bus');
                    $table->unsignedBigInteger('seen')->default(0);
                    $table->boolean('watching')->default(false);
                    $table->timestamp('joined_at')->nullable();
                    $table->timestamp('last_seen_at')->nullable();
                    $table->primary(['agent', 'bus']);
                });

                $schema()->create('activity', function (Blueprint $table) {
                    $table->id();
                    $table->unsignedBigInteger('event_id')->nullable();
                    $table->string('bus')->nullable();
                    $table->string('agent');
                    $table->string('action');
                    $table->boolean('ok');
                    $table->timestamp('created_at');
                });

                DB::connection('aibus')->table('buses')->insert([
                    'name' => 'local', 'is_default' => true, 'remote' => null, 'settings' => null, 'created_at' => now(),
                ]);
            },

            // Remote buses: a bus can have one remote, set up with a driver (config aibus.remote_drivers) and that
            // driver's settings. Events get the remote's order and ref, and each remote bus a cursor.
            2 => function () use ($schema) {
                $schema()->table('buses', function (Blueprint $table) {
                    $table->text('remote_settings')->nullable();
                    $table->string('remote_handle')->nullable();
                });

                $schema()->table('events', function (Blueprint $table) {
                    $table->unsignedBigInteger('remote_seq')->nullable();
                    $table->string('remote_ref')->nullable();
                    $table->string('client_ref')->nullable();
                    $table->text('remote_error')->nullable();
                    $table->unique(['bus', 'remote_seq']);
                });

                $schema()->create('remote_cursors', function (Blueprint $table) {
                    $table->string('bus')->primary();
                    $table->text('cursor')->nullable();
                    $table->timestamp('synced_at')->nullable();
                });
            },

            // An answered CHECK IN REQUEST is finished: it left the open items only from this version on.
            3 => function () {
                DB::connection('aibus')->table('items')
                    ->where('type', 'CHECK IN REQUEST')->where('state', 'answered')->whereNull('finished_at')
                    ->update(['finished_at' => DB::raw('updated_at')]);
            },

            // The version of the message standard each bus is on; what was there is on version 1 until MoveToVersion2
            // moves it. A PR on version 2 has review places. `problems`: why a message from a remote does not count.
            4 => function () use ($schema) {
                $schema()->table('buses', function (Blueprint $table) {
                    $table->unsignedInteger('standard')->default(1);
                });

                $schema()->table('items', function (Blueprint $table) {
                    $table->unsignedInteger('reviewers')->nullable();
                    $table->json('places')->nullable();
                });

                $schema()->table('events', function (Blueprint $table) {
                    $table->text('problems')->nullable();
                });
            },

            // How far the review of an open PR is: its status and how many reviewers approved. Worked out from the thread, so the
            // service fills it for the PRs that are there already (BusStore::fillReviews()).
            5 => function () use ($schema) {
                $schema()->table('items', function (Blueprint $table) {
                    $table->string('review')->nullable();
                    $table->unsignedInteger('approvals')->nullable();
                });
            },
        ];
    }
}
