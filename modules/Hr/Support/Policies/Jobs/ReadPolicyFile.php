<?php

declare(strict_types=1);

namespace Modules\Hr\Support\Policies\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Modules\Hr\Models\PolicyDocument;
use Modules\Hr\Support\Employees\HrMedia;
use Modules\Hr\Support\Files\HrFiles;
use Modules\Hr\Support\Journeys\PolicyAcknowledgements;
use Modules\Hr\Support\Policies\PolicyFileReader;
use Modules\Hr\Support\Policies\PolicyFileUnavailable;
use Throwable;

/**
 * Reads a policy's file into its text, in the background. The text is only
 * swapped in when the reading succeeded, so a replaced policy stays readable
 * meanwhile. A new version moves source_modified_at, which asks everyone who
 * had agreed to agree again, and tells them. A failure leaves the policy
 * "failed" with the reason HR is shown.
 */
class ReadPolicyFile implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 1;

    public int $timeout = 600;

    public function __construct(public readonly int $documentId, public readonly bool $newVersion = false) {}

    public function handle(PolicyFileReader $reader, PolicyAcknowledgements $acknowledgements): void
    {
        $document = PolicyDocument::query()->find($this->documentId);
        $media = $document?->media_id !== null ? HrMedia::find((int) $document->media_id) : null;
        if ($document === null || $media === null || HrMedia::path($media) === null) {
            return;
        }

        try {
            $text = HrFiles::withLocalPath($media, fn (string $path): string => $reader->read($path, HrMedia::extension($media)))
                ?? throw new PolicyFileUnavailable;
        } catch (PolicyFileUnavailable) {
            $this->fail($document, 'unavailable');

            return;
        } catch (Throwable $e) {
            report($e);
            $this->fail($document, 'unreadable');

            return;
        }

        $document->forceFill([
            'content' => $text,
            'read_status' => PolicyDocument::READY,
            'read_error' => null,
            'source_modified_at' => now(),
        ])->save();

        if ($this->newVersion) {
            $acknowledgements->notifyNewVersion($document);
        }
    }

    private function fail(PolicyDocument $document, string $reason): void
    {
        $document->forceFill(['read_status' => PolicyDocument::FAILED, 'read_error' => $reason])->save();
    }
}
