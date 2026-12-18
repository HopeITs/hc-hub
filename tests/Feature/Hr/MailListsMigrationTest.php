<?php

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
| The mailing lists are loaded by the migration that creates their tables, outside the test suite
| only. The rule columns arrive in a later migration, so the load has to work on the table as its
| own migration left it: going through the MailList model, which already knows the later columns,
| stopped `php artisan migrate` on every new database.
|
| A schema change commits, so the first test is not undone by its transaction: afterEach puts the
| rule columns back and empties the lists.
*/

beforeEach(function () {
    $this->createTables = require base_path('modules/Hr/database/migrations/2026_11_17_105515_create_mail_lists_tables.php');
    $this->addRules = require base_path('modules/Hr/database/migrations/2026_11_20_090100_add_rules_to_mail_lists.php');
    $this->outsideTheTestSuite = fn () => $this->app->instance('env', 'local');
});

afterEach(function () {
    if (! Schema::hasColumn('mail_lists', 'rule_type')) {
        $this->addRules->up();
    }

    DB::table('mail_lists')->delete();
});

test('a database stopped before the rule columns loads the data file, then gets the three known rules', function () {
    $file = collect(json_decode((string) file_get_contents(base_path('modules/Hr/database/data/mail-lists.json')), true));
    $this->addRules->down();
    ($this->outsideTheTestSuite)();

    $this->createTables->up();
    $this->addRules->up();

    $board = DB::table('mail_lists')->where('address', 'board@hcsyria.org')->value('id');

    expect(DB::table('mail_lists')->orderBy('position')->pluck('address')->all())->toBe($file->pluck('address')->all())
        ->and(DB::table('mail_list_members')->count())->toBe($file->sum(fn (array $list): int => count($list['emails'])))
        ->and(DB::table('mail_list_members')->where('status', '!=', 'active')->count())->toBe(0)
        ->and(DB::table('mail_list_members')->where('mail_list_id', $board)->orderBy('id')->pluck('email')->all())
        ->toBe($file->firstWhere('address', 'board@hcsyria.org')['emails'])
        ->and(DB::table('mail_lists')->whereNotNull('rule_type')->orderBy('position')->pluck('rule_type', 'address')->all())
        ->toBe(['team@hcsyria.org' => 'all_staff', 'managers@hcsyria.org' => 'custom', 'board@hcsyria.org' => 'board'])
        ->and(DB::table('mail_lists')->where('rule_managers_only', true)->pluck('address')->all())->toBe(['managers@hcsyria.org']);
});

test('lists that already exist are left alone', function () {
    DB::table('mail_lists')->insert(['name' => 'Kept', 'address' => 'kept@hcsyria.org', 'created_at' => now(), 'updated_at' => now()]);
    ($this->outsideTheTestSuite)();

    $this->createTables->up();

    expect(DB::table('mail_lists')->pluck('address')->all())->toBe(['kept@hcsyria.org'])
        ->and(DB::table('mail_list_members')->count())->toBe(0);
});

test('inside the test suite nothing is loaded', function () {
    $this->createTables->up();

    expect(DB::table('mail_lists')->count())->toBe(0);
});
