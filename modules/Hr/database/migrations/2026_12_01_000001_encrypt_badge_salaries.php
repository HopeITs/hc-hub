<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Modules\Hr\Support\SalaryCipher;
use stdClass;

/**
 * Salary-increase badges carry the old and the new pay (current_salary,
 * new_salary). They now sit under the EncryptedSalary cast like every other
 * pay figure, so the columns become text and each plain figure on file is
 * encrypted in place.
 *
 * Re-runnable: a value that already carries a ciphertext envelope
 * (SalaryCipher::looksEncrypted, a shape check, not a decrypt) is left alone,
 * so a partly converted table is never encrypted twice — even on a host
 * without the key.
 */
return new class extends Migration
{
    private const COLUMNS = ['current_salary', 'new_salary'];

    public function up(): void
    {
        Schema::table('badges', function (Blueprint $table): void {
            $table->text('current_salary')->nullable()->change();
            $table->text('new_salary')->nullable()->change();
        });

        $this->encryptRows();
    }

    public function down(): void
    {
        $this->decryptRows();

        Schema::table('badges', function (Blueprint $table): void {
            $table->decimal('current_salary', 10, 2)->nullable()->change();
            $table->decimal('new_salary', 10, 2)->nullable()->change();
        });
    }

    /**
     * Encrypt every plain figure still on file; ciphertext is skipped.
     */
    public function encryptRows(): void
    {
        $cipher = app(SalaryCipher::class);

        $this->eachRow(function (stdClass $badge) use ($cipher): array {
            $changes = [];

            foreach (self::COLUMNS as $column) {
                $value = $badge->{$column};

                if ($value === null || $value === '' || $cipher->looksEncrypted((string) $value)) {
                    continue;
                }

                $changes[$column] = $cipher->encrypt(number_format((float) $value, 2, '.', ''));
            }

            return $changes;
        });
    }

    /**
     * Turn every ciphertext back into its figure. A value this host cannot
     * decrypt stops the rollback rather than being blanked: the decimal
     * column could not hold it, and losing pay history is not a rollback.
     */
    public function decryptRows(): void
    {
        $cipher = app(SalaryCipher::class);

        $this->eachRow(function (stdClass $badge) use ($cipher): array {
            $changes = [];

            foreach (self::COLUMNS as $column) {
                $value = $badge->{$column};

                if ($value === null || ! $cipher->looksEncrypted((string) $value)) {
                    continue;
                }

                $plain = $cipher->decrypt((string) $value);

                if ($plain === null) {
                    throw new RuntimeException("Badge {$badge->id}: {$column} cannot be decrypted with the configured salary key; rollback stopped.");
                }

                $changes[$column] = number_format((float) $plain, 2, '.', '');
            }

            return $changes;
        });
    }

    /**
     * @param  Closure(stdClass): array<string, string>  $convert
     */
    private function eachRow(Closure $convert): void
    {
        DB::table('badges')
            ->select(['id', ...self::COLUMNS])
            ->where(fn ($query) => $query->whereNotNull('current_salary')->orWhereNotNull('new_salary'))
            ->chunkById(500, function ($badges) use ($convert): void {
                foreach ($badges as $badge) {
                    $changes = $convert($badge);

                    if ($changes !== []) {
                        DB::table('badges')->where('id', $badge->id)->update($changes);
                    }
                }
            });
    }
};
