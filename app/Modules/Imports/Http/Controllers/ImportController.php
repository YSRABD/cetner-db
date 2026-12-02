<?php

namespace App\Modules\Imports\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Employees\Http\Requests\DecisionRequest;
use App\Modules\Employees\Support\ValueLabels;
use App\Modules\Identity\Support\DataAccess;
use App\Modules\Imports\Actions\DecideImport;
use App\Modules\Imports\Actions\StageImport;
use App\Modules\Imports\Enums\Duplicates;
use App\Modules\Imports\Enums\ImportSheet;
use App\Modules\Imports\Http\Requests\ImportIndexRequest;
use App\Modules\Imports\Http\Requests\ImportRowsRequest;
use App\Modules\Imports\Http\Requests\RemapImportRequest;
use App\Modules\Imports\Http\Requests\UploadImportRequest;
use App\Modules\Imports\Http\Resources\ImportResource;
use App\Modules\Imports\Http\Resources\ImportRowResource;
use App\Modules\Imports\Models\Import;
use App\Modules\Imports\Models\ImportRow;
use App\Modules\Imports\Support\ImportColumns;
use App\Modules\Records\Support\RecordLabels;
use App\Support\ArabicText;
use Dedoc\Scramble\Attributes\Response as ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/** Importing the owner's workbooks (D-053). */
class ImportController extends Controller
{
    /** «سجل الإستيراد السابق»: every import, newest first; a user kept from any data sees their own only (D-058). */
    public function index(ImportIndexRequest $request): AnonymousResourceCollection
    {
        $f = $request->validated();

        $imports = Import::query()->with(['uploader', 'decider'])
            ->when(DataAccess::current()->restricted(), fn ($q) => $q->where('uploaded_by', $request->user()->id))
            ->when($f['status'] ?? null, fn ($q, $s) => $q->where('status', $s))
            ->when(! empty($f['mine']), fn ($q) => $q->where('uploaded_by', $request->user()->id))
            ->orderByDesc('uploaded_at')->orderBy('id')
            ->paginate((int) ($f['per_page'] ?? 25))->withQueryString();

        ImportResource::prepareActions($imports->getCollection());

        return ImportResource::collection($imports);
    }

    /**
     * Upload a workbook (multipart/form-data): checked and staged, nothing imported yet. Refused (422, `file`) when it
     * is not an .xlsx, holds macros, was imported already, or a present sheet lacks a required column.
     */
    public function store(UploadImportRequest $request, StageImport $action): ImportResource
    {
        $import = $action->handle($request->file('file'), Duplicates::from($request->validated('duplicates') ?? 'skip'), $request->user());

        return $this->one($import);
    }

    /** The import: its state, its counts by sheet, each sheet's column matching. */
    public function show(Request $request, Import $import): ImportResource
    {
        $this->ensureSeen($request, $import);

        return $this->one($import);
    }

    /**
     * Say what the titles the import did not recognise are (D-058): `columns` is `{sheet: {letter: target}}`, the
     * targets from `imports/columns/{sheet}`, null to take one back. The uploader's, while it waits: the workbook is
     * read again as a new import (201) that replaces this one, cancelled.
     */
    public function remap(RemapImportRequest $request, Import $import, StageImport $action): JsonResponse
    {
        return $this->one($action->remap($import, $request->validated('columns'), $request->user()))->response()->setStatusCode(201);
    }

    /** What a sheet's columns can be read as, for `remap`: `{target, label}` in the workbook's order. */
    #[ApiResponse(200, type: 'array{data: list<array{target: string, label: string}>}')]
    public function targets(string $sheet): array
    {
        return ['data' => collect(ImportColumns::targets(ImportSheet::from($sheet)))
            ->map(fn (string $label, string $target) => ['target' => $target, 'label' => $label])->values()->all()];
    }

    /** A user kept from any data reads their own imports only (D-058). */
    private function ensureSeen(Request $request, Import $import): void
    {
        if (DataAccess::current()->restricted() && $import->uploaded_by !== $request->user()->id) {
            throw new NotFoundHttpException;
        }
    }

    /** «معاينة البيانات»: the staged rows by line, with what is wrong with each. */
    public function rows(ImportRowsRequest $request, Import $import): AnonymousResourceCollection
    {
        $this->ensureSeen($request, $import);
        $f = $request->validated();
        ImportRowResource::$labels = new ValueLabels;
        ImportRowResource::$recordLabels = new RecordLabels;

        return ImportRowResource::collection(ImportRow::query()->where('import_id', $import->id)
            ->when($f['sheet'] ?? null, fn ($q, $s) => $q->where('sheet', $s))
            ->when($f['status'] ?? null, fn ($q, $s) => $q->where('status', $s))
            ->when($f['personal_number'] ?? null, fn ($q, $n) => $q->where('personal_number', $n))
            ->when($f['line'] ?? null, fn ($q, $line) => $q->where('line', $line))
            ->when(trim($f['q'] ?? '') !== '', function ($q) use ($f) {
                $text = trim($f['q']);
                $digits = ArabicText::digitsToAscii($text);
                $q->where(fn ($w) => $w->where('personal_number', 'like', addcslashes($digits, '%_\\').'%')
                    ->orWhere('full_name', 'ilike', '%'.addcslashes($text, '%_\\').'%'));
            })
            ->orderByRaw("array_position(ARRAY['employees','movements','attendance','conduct','debts']::varchar[], sheet)")->orderBy('line')
            ->paginate((int) ($f['per_page'] ?? 50))->withQueryString());
    }

    /**
     * Approve it (no row «غير صالحة» left): written after the response, whole or not at all; follow `status`
     * («قيد الاستيراد» then «مستورد» or «فشل الاستيراد»).
     */
    public function approve(DecisionRequest $request, Import $import, DecideImport $action): ImportResource
    {
        return $this->one($action->approve($import, $request->user(), $request->note()));
    }

    /** Send it back with a reason: its uploader is told. */
    public function reject(DecisionRequest $request, Import $import, DecideImport $action): ImportResource
    {
        return $this->one($action->reject($import, $request->user(), (string) $request->note()));
    }

    /** Take back one's own upload. */
    public function cancel(Request $request, Import $import, DecideImport $action): ImportResource
    {
        return $this->one($action->cancel($import, $request->user()));
    }

    private function one(Import $import): ImportResource
    {
        $resource = new ImportResource($import->refresh()->load(['uploader', 'decider']));
        $resource->withColumns = true;

        return $resource;
    }
}
