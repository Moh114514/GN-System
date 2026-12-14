<?php

namespace App\Modules\DataImport\Presentation\Livewire;

use App\Modules\DataImport\Application\Services\ImportAuthorization;
use App\Modules\DataImport\Application\Services\ImportBatchCommitter;
use App\Modules\DataImport\Application\Services\ImportBatchRollback;
use App\Modules\DataImport\Application\Services\ImportIssueReportGenerator;
use App\Modules\DataImport\Application\Services\ImportReferenceManager;
use App\Modules\DataImport\Application\Services\ImportReferenceReadiness;
use App\Modules\DataImport\Application\Services\ImportRowAdjudicator;
use App\Modules\DataImport\Application\Services\ImportTemplateGenerator;
use App\Modules\DataImport\Domain\ImportBatchStatus;
use App\Modules\DataImport\Infrastructure\EncryptedImportStorage;
use App\Modules\DataImport\Infrastructure\Models\ImportBatch;
use App\Modules\DataImport\Infrastructure\Models\ImportFile;
use App\Modules\DataImport\Jobs\ParseImportBatch;
use Flux\Flux;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\View\View;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Component;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use Livewire\WithFileUploads;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

#[Layout('layouts.app')]
class ImportManager extends Component
{
    use WithFileUploads;

    /** @var array<int, TemporaryUploadedFile> */
    public array $uploads = [];

    public ?string $selectedBatchId = null;

    public string $institutionCode = '';

    public string $institutionName = '';

    public string $institutionAliases = '';

    /** @var array<int, string> */
    public array $ignoreReasons = [];

    public function render(): View
    {
        abort_unless(auth()->user()->hasPermission('imports.historical.view'), 403);

        return view('livewire.data-imports.import-manager')->title(__('imports.historical.title'));
    }

    public function stageUploads(
        EncryptedImportStorage $storage,
        ImportReferenceReadiness $readiness,
    ): void {
        abort_unless(auth()->user()->hasPermission('imports.historical.upload'), 403);
        abort_unless(auth()->user()->hasPermission('imports.historical.preflight'), 403);
        $this->validate([
            'uploads' => ['required', 'array', 'min:1', 'max:5'],
            'uploads.*' => [
                'file',
                'mimes:'.implode(',', config('data-import.allowed_extensions')),
                'max:'.config('data-import.max_file_kilobytes'),
            ],
        ]);

        $referenceState = $readiness->inspect();
        if (! $referenceState['ready']) {
            $this->addError(
                'uploads',
                __('imports.toast.readiness_error', ['issues' => implode('、', $referenceState['issues'])]),
            );

            return;
        }

        $userId = Auth::id();
        abort_unless(is_int($userId), 403);

        $batch = ImportBatch::query()->create([
            'created_by' => $userId,
            'kind' => 'historical',
            'status' => ImportBatchStatus::Uploaded,
        ]);

        foreach ($this->uploads as $upload) {
            $stored = $storage->store($batch->id, $upload);
            ImportFile::query()->create([
                'import_batch_id' => $batch->id,
                'original_name' => $upload->getClientOriginalName(),
                'extension' => strtolower($upload->getClientOriginalExtension()),
                'mime_type' => $upload->getMimeType(),
                'size_bytes' => $stored['size'],
                'sha256' => $stored['sha256'],
                'encrypted_path' => $stored['path'],
                'status' => 'uploaded',
            ]);
        }

        $snapshot = app(ImportAuthorization::class)->capture($batch, 'upload');
        ParseImportBatch::dispatch($batch->id, app()->getLocale(), $snapshot);
        $this->selectedBatchId = $batch->id;
        $this->reset('uploads');
        unset($this->batches, $this->selectedBatch);

        Flux::toast(variant: 'success', text: __('imports.toast.historical_uploaded'));
    }

    public function downloadStructureExample(ImportTemplateGenerator $templates): BinaryFileResponse
    {
        abort_unless(auth()->user()->hasPermission('imports.historical.templates.download'), 403);

        return response()
            ->download($templates->structureExample(), __('imports.historical.files.structure_example'))
            ->deleteFileAfterSend();
    }

    public function downloadImportableSimulation(ImportTemplateGenerator $templates): BinaryFileResponse
    {
        abort_unless(auth()->user()->hasPermission('imports.historical.templates.download'), 403);

        return response()
            ->download($templates->importableSimulation(), __('imports.historical.files.simulation'))
            ->deleteFileAfterSend();
    }

    public function selectBatch(string $batchId): void
    {
        $this->selectedBatchId = $batchId;
        unset($this->selectedBatch);
    }

    public function reparse(): void
    {
        abort_unless(auth()->user()->hasPermission('imports.historical.reparse'), 403);
        $batch = $this->ownedBatch();
        $snapshot = app(ImportAuthorization::class)->capture($batch, 'reparse');
        ParseImportBatch::dispatch($batch->id, app()->getLocale(), $snapshot);
        unset($this->batches, $this->selectedBatch);
        Flux::toast(variant: 'success', text: __('imports.toast.reparse'));
    }

    public function saveInstitution(ImportReferenceManager $references): void
    {
        abort_unless(auth()->user()->hasPermission('imports.historical.issues.resolve'), 403);
        $validated = $this->validate([
            'institutionCode' => ['required', 'string', 'max:32', 'regex:/^[A-Za-z0-9_-]+$/'],
            'institutionName' => ['required', 'string', 'max:160'],
            'institutionAliases' => ['nullable', 'string', 'max:1000'],
        ]);

        $references->upsertInstitution(
            $validated['institutionCode'],
            $validated['institutionName'],
            preg_split('/[,，\\r\\n]+/u', $validated['institutionAliases']) ?: [],
        );
        $this->reset('institutionCode', 'institutionName', 'institutionAliases');
        Flux::toast(variant: 'success', text: __('imports.toast.institution_saved'));
    }

    public function ignoreRow(int $rowId, ImportRowAdjudicator $adjudicator): void
    {
        abort_unless(auth()->user()->hasPermission('imports.historical.issues.resolve'), 403);
        $batch = $this->ownedBatch();
        $row = $batch->rows()->findOrFail($rowId);
        $reason = trim($this->ignoreReasons[$rowId] ?? '');
        if ($reason === '') {
            $this->addError("ignoreReasons.{$rowId}", __('imports.toast.ignore_reason_required'));

            return;
        }

        $userId = Auth::id();
        abort_unless(is_int($userId), 403);
        $adjudicator->ignore($row, $userId, $reason);
        unset($this->ignoreReasons[$rowId], $this->batches, $this->selectedBatch);
        Flux::toast(variant: 'success', text: __('imports.toast.row_ignored'));
    }

    public function commitBatch(ImportBatchCommitter $committer): void
    {
        abort_unless(auth()->user()->hasPermission('imports.historical.commit'), 403);
        $batch = $this->ownedBatch();
        $committer->commit($batch);
        unset($this->batches, $this->selectedBatch);
        Flux::toast(variant: 'success', text: __('imports.toast.import_completed'));
    }

    public function rollback(ImportBatchRollback $rollback): void
    {
        abort_unless(auth()->user()->hasPermission('imports.historical.rollback'), 403);
        $userId = Auth::id();
        abort_unless(is_int($userId), 403);
        $rollback->rollback($this->ownedBatch(), $userId);
        unset($this->batches, $this->selectedBatch);
        Flux::toast(variant: 'success', text: __('imports.toast.rolled_back'));
    }

    public function downloadErrors(?ImportIssueReportGenerator $reports = null): BinaryFileResponse
    {
        abort_unless(auth()->user()->hasPermission('imports.historical.issues.download'), 403);

        return ($reports ?? app(ImportIssueReportGenerator::class))->download($this->ownedBatch());
    }

    /** @return Collection<int, ImportBatch> */
    #[Computed]
    public function batches(): Collection
    {
        abort_unless(auth()->user()->hasPermission('imports.historical.view'), 403);

        return ImportBatch::query()
            ->where('kind', 'historical')->when(! auth()->user()->isSuperAdmin(), fn ($q) => $q->where('created_by', auth()->id()))
            ->withCount('files')
            ->latest()
            ->limit(20)
            ->get();
    }

    #[Computed]
    public function selectedBatch(): ?ImportBatch
    {
        abort_unless(auth()->user()->hasPermission('imports.historical.view'), 403);
        if ($this->selectedBatchId === null) {
            return null;
        }

        return ImportBatch::query()
            ->where('kind', 'historical')->when(! auth()->user()->isSuperAdmin(), fn ($q) => $q->where('created_by', auth()->id()))
            ->with(['files', 'issues' => fn ($query) => $query->latest('id')->limit(100), 'rows' => fn ($query) => $query->orderBy('id')->limit(50)])
            ->find($this->selectedBatchId);
    }

    /**
     * @return array{
     *     ready: bool,
     *     issues: array<int, string>,
     *     agent_types: array<int, array{code: string, name: string}>,
     *     institutions: array<int, array{code: string, name: string}>,
     * }
     */
    #[Computed]
    public function referenceReadiness(): array
    {
        abort_unless(auth()->user()->hasPermission('imports.historical.preflight'), 403);

        return app(ImportReferenceReadiness::class)->inspect();
    }

    private function ownedBatch(): ImportBatch
    {
        abort_if($this->selectedBatchId === null, 404);

        return ImportBatch::query()
            ->where('kind', 'historical')->when(! auth()->user()->isSuperAdmin(), fn ($q) => $q->where('created_by', auth()->id()))
            ->findOrFail($this->selectedBatchId);
    }
}
