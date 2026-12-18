<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * The organisation's mailing lists (managers@, hope.aleppo@ ...) and their members' addresses.
 * A member is 'active' when already in the group at the mail provider, 'pending' when added here
 * and waiting for whoever holds the provider's control panel to add and confirm them.
 *
 * The lists are loaded once from modules/Hr/database/data/mail-lists.json when none exist yet
 * (never in the test suite, which starts empty); `php artisan mail-lists:load` reloads them.
 *
 * The load writes through the query builder, to the columns created here, and never through the
 * MailList model or MailListImporter: those follow the latest schema (the model defaults
 * rule_managers_only, a column 2026_11_20_090100 adds), which stopped `migrate` on every new
 * database. Each table is created only when missing, so a database stopped there is finished by
 * the next `migrate`.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('mail_lists')) {
            Schema::create('mail_lists', function (Blueprint $table): void {
                $table->id();
                $table->string('name', 120);
                $table->string('address', 190)->unique();
                $table->unsignedSmallInteger('position')->default(0);
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('mail_list_members')) {
            Schema::create('mail_list_members', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('mail_list_id')->constrained('mail_lists')->cascadeOnDelete();
                $table->string('email', 190);
                $table->string('status', 16)->default('active');
                $table->foreignId('added_by_user_id')->nullable()->constrained('users')->nullOnDelete();
                $table->foreignId('confirmed_by_user_id')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamp('confirmed_at')->nullable();
                $table->timestamps();

                $table->unique(['mail_list_id', 'email']);
                $table->index('email');
                $table->index('status');
            });
        }

        if (! app()->runningUnitTests() && DB::table('mail_lists')->doesntExist()) {
            $this->loadLists();
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('mail_list_members');
        Schema::dropIfExists('mail_lists');
    }

    /**
     * Every list of the data file, in the file's order, with its members as already in the group.
     */
    private function loadLists(): void
    {
        $path = dirname(__DIR__).'/data/mail-lists.json';

        $decoded = is_file($path) ? json_decode((string) file_get_contents($path), true) : null;

        /** @var list<array{address: string, name: string, emails: list<string>}> $lists */
        $lists = is_array($decoded) ? array_values($decoded) : [];

        DB::transaction(function () use ($lists): void {
            $now = now();

            foreach ($lists as $position => $list) {
                $listId = DB::table('mail_lists')->insertGetId([
                    'name' => $list['name'],
                    'address' => Str::lower($list['address']),
                    'position' => $position,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);

                $emails = array_unique(array_map(fn (string $email): string => Str::lower(trim($email)), $list['emails']));

                DB::table('mail_list_members')->insert(array_map(fn (string $email): array => [
                    'mail_list_id' => $listId,
                    'email' => $email,
                    'status' => 'active',
                    'created_at' => $now,
                    'updated_at' => $now,
                ], array_values($emails)));
            }
        });
    }
};
