<?php

declare(strict_types=1);

namespace Modules\Hr\Support;

use Illuminate\Support\Facades\DB;
use Modules\Hr\Casts\PayloadWithEncryptedSalary;
use stdClass;

/**
 * Encrypts the pay figures on file that are still plain: what hc-hr stores in
 * the clear (a badge's money and salaries, a recruitment request's salary in
 * its row, its draft, its frozen versions and its edit history) arrives plain
 * through hub:import-hr, and older rows were written before the casts.
 *
 * Re-runnable: a value already carrying a ciphertext envelope is left alone
 * (SalaryCipher::looksEncrypted, a shape check), so it never encrypts twice,
 * even on a host without the key. Writes go straight to the tables: no model
 * event, no activity entry.
 */
final class PlainPayFigures
{
    /** Columns holding one figure each, by table. */
    private const array FigureColumns = [
        'badges' => ['amount', 'current_salary', 'new_salary'],
        'recruitment_request_position_details' => ['salary_amount'],
    ];

    /** JSON columns whose `salary_amount` keys hold figures, by table. */
    private const array PayloadColumns = [
        'recruitment_requests' => 'draft_payload_json',
        'recruitment_request_versions' => 'snapshot_json',
        'recruitment_request_events' => 'meta',
    ];

    public function __construct(private readonly SalaryCipher $cipher) {}

    /**
     * @return array<string, int> table => rows rewritten
     */
    public function encrypt(): array
    {
        $rewritten = [];

        foreach (self::FigureColumns as $table => $columns) {
            $rewritten[$table] = $this->eachRow($table, $columns, function (stdClass $row) use ($columns): array {
                $changes = [];

                foreach ($columns as $column) {
                    $value = $row->{$column};

                    if ($value !== null && $value !== '' && ! $this->cipher->looksEncrypted((string) $value)) {
                        $changes[$column] = $this->cipher->encrypt(number_format((float) $value, 2, '.', ''));
                    }
                }

                return $changes;
            });
        }

        foreach (self::PayloadColumns as $table => $column) {
            $rewritten[$table] = $this->eachRow($table, [$column], function (stdClass $row) use ($column): array {
                $payload = $row->{$column} === null ? null : json_decode((string) $row->{$column}, true);

                if (! is_array($payload)) {
                    return [];
                }

                $encrypted = PayloadWithEncryptedSalary::encryptIn($payload);

                return $encrypted === $payload ? [] : [$column => json_encode($encrypted, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)];
            }, like: '%salary_amount%');
        }

        return $rewritten;
    }

    /**
     * @param  list<string>  $columns
     * @param  callable(stdClass): array<string, string>  $convert
     */
    private function eachRow(string $table, array $columns, callable $convert, ?string $like = null): int
    {
        $rewritten = 0;

        DB::table($table)
            ->select(['id', ...$columns])
            ->where(function ($query) use ($columns, $like): void {
                foreach ($columns as $column) {
                    $like === null ? $query->orWhereNotNull($column) : $query->orWhere($column, 'like', $like);
                }
            })
            ->chunkById(500, function ($rows) use ($table, $convert, &$rewritten): void {
                foreach ($rows as $row) {
                    $changes = $convert($row);

                    if ($changes !== []) {
                        DB::table($table)->where('id', $row->id)->update($changes);
                        $rewritten++;
                    }
                }
            });

        return $rewritten;
    }
}
