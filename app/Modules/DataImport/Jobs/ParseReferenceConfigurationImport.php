<?php

namespace App\Modules\DataImport\Jobs;

use App\Infrastructure\Localization\SupportedLocale;
use App\Modules\DataImport\Application\Services\ImportAuthorization;
use App\Modules\DataImport\Application\Services\ReferenceConfigurationImportCommitter;
use App\Modules\DataImport\Application\Services\ReferenceConfigurationImportParser;
use App\Modules\DataImport\Domain\ImportBatchStatus;
use App\Modules\DataImport\Infrastructure\Models\ImportBatch;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

class ParseReferenceConfigurationImport implements ShouldQueue
{
    use Queueable;

    /** @var array<string, mixed>|null */
    public ?array $authorization = null;

    /** @param array<string, mixed>|null $authorization */
    public function __construct(
        public readonly string $batchId,
        public readonly ?string $locale = null,
        ?array $authorization = null,
    ) {
        $this->authorization = $authorization;
    }

    public function handle(
        ReferenceConfigurationImportParser $parser,
        ReferenceConfigurationImportCommitter $committer,
    ): void {
        $previousLocale = app()->getLocale();
        app()->setLocale((SupportedLocale::fromCandidate($this->locale) ?? SupportedLocale::default())->value);
        try {
            $batch = ImportBatch::query()
                ->where('kind', 'reference_configuration')
                ->with('files')
                ->findOrFail($this->batchId);
            try {
                app(ImportAuthorization::class)->execute($batch, $this->authorization, function () use ($batch, $parser, $committer): void {
                    $parser->parse($batch);
                    $batch->refresh();
                    if ($batch->status === ImportBatchStatus::Validated) {
                        try {
                            $committer->dryRun($batch);
                        } catch (Throwable $exception) {
                            $batch->update([
                                'status' => ImportBatchStatus::Failed,
                            ]);
                            throw $exception;
                        }
                    }
                });
            } catch (AuthorizationException $exception) {
                if ($this->job !== null) {
                    $this->fail($exception);

                    return;
                }
                throw $exception;
            }
        } finally {
            app()->setLocale($previousLocale);
        }
    }
}
