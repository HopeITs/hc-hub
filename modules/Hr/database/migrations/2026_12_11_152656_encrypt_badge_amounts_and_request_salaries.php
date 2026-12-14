<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Modules\Hr\Casts\PayloadWithEncryptedSalary;
use Modules\Hr\Support\PlainPayFigures;
use Modules\Hr\Support\SalaryCipher;

/**
 * The last pay figures kept in the clear (owner decision 2026-12-11): a badge's
 * money (badges.amount: a fine or reward, or the days of a leave badge) and a
 * recruitment request's salary, in its details row and in the JSON of its
 * draft, its frozen versions and its edit history. The two figure columns
 * become text, and every plain figure on file is encrypted (PlainPayFigures,
 * re-runnable).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('badges', function (Blueprint $table): void {
            $table->text('amount')->nullable()->change();
        });

        Schema::table('recruitment_request_position_details', function (Blueprint $table): void {
            $table->text('salary_amount')->nullable()->change();
        });

        app(PlainPayFigures::class)->encrypt();
    }

    /**
     * Back to plain figures. A value this host cannot decrypt stops the
     * rollback rather than being blanked.
     */
    public function down(): void
    {
        $cipher = app(SalaryCipher::class);
        $plain = function (?string $value, string $where) use ($cipher): ?string {
            if ($value === null || ! $cipher->looksEncrypted($value)) {
                return $value;
            }

            return $cipher->decrypt($value) ?? throw new RuntimeException("{$where} cannot be decrypted with the configured salary key; rollback stopped.");
        };

        foreach (['badges' => 'amount', 'recruitment_request_position_details' => 'salary_amount'] as $table => $column) {
            DB::table($table)->whereNotNull($column)->select(['id', $column])->chunkById(500, function ($rows) use ($table, $column, $plain): void {
                foreach ($rows as $row) {
                    $figure = $plain($row->{$column}, "{$table} {$row->id}");

                    // The request's salary was a whole number before.
                    if ($figure !== null && $column === 'salary_amount') {
                        $figure = (string) (int) round((float) $figure);
                    }

                    DB::table($table)->where('id', $row->id)->update([$column => $figure]);
                }
            });
        }

        foreach (['recruitment_requests' => 'draft_payload_json', 'recruitment_request_versions' => 'snapshot_json', 'recruitment_request_events' => 'meta'] as $table => $column) {
            DB::table($table)->where($column, 'like', '%salary_amount%')->select(['id', $column])->chunkById(500, function ($rows) use ($table, $column): void {
                foreach ($rows as $row) {
                    $payload = json_decode((string) $row->{$column}, true);

                    if (is_array($payload)) {
                        DB::table($table)->where('id', $row->id)->update([$column => json_encode(PayloadWithEncryptedSalary::decryptIn($payload), JSON_UNESCAPED_UNICODE)]);
                    }
                }
            });
        }

        Schema::table('badges', function (Blueprint $table): void {
            $table->decimal('amount', 10, 2)->nullable()->change();
        });

        Schema::table('recruitment_request_position_details', function (Blueprint $table): void {
            $table->integer('salary_amount')->nullable()->change();
        });
    }
};
