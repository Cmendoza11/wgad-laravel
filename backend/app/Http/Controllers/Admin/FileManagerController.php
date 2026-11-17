<?php

namespace App\Http\Controllers\Admin;

use App\Enums\ProposalStatus;
use App\Http\Controllers\Controller;
use App\Models\Office;
use App\Models\Proposal;
use App\Services\Gad\ProposalFileCatalog;
use App\Support\Audit;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * Admin → File Manager: every proposal file, organised by year, college/office, proposal and version.
 * Read and download only: the files themselves change through the evaluation workflow.
 */
class FileManagerController extends Controller
{
    public function __construct(private ProposalFileCatalog $catalog) {}

    public function index(Request $request): JsonResponse
    {
        $filters = $this->filters($request);

        $proposals = $this->catalog->query($filters)
            ->with(['sender:id,name', 'office:id,name,code', 'revisions'])
            ->latest('submitted_at')
            ->latest('id')
            ->paginate(10)
            ->withQueryString();

        $proposals->getCollection()->transform(fn (Proposal $p) => [
            'id' => $p->id,
            'title' => $p->title,
            'status' => $p->status,
            'proponent' => $p->sender?->name,
            'office' => $p->office?->only(['id', 'name', 'code']),
            'folder' => ProposalFileCatalog::folderPath($p),
            'submitted_at' => $p->submitted_at,
            // Storage paths stay on the server; the browser only gets names, sizes and download routes.
            'versions' => array_map(fn (array $v) => [
                ...$v,
                'files' => array_map(fn (array $f) => collect($f)->except('path')->all(), $v['files']),
            ], $this->catalog->versions($p)),
        ]);

        return response()->json([
            'folders' => $this->catalog->folders(),
            'proposals' => $proposals,
            'filters' => (object) array_filter($filters, fn ($v) => $v !== null),
        ]);
    }

    /**
     * One ZIP of a folder (a year, a college/office in a year) or of one proposal, in the same folder layout.
     */
    public function archive(Request $request): BinaryFileResponse
    {
        $filters = $this->filters($request);
        $proposalId = $request->integer('proposal_id') ?: null;

        $proposals = $this->catalog->query($proposalId ? [] : $filters)
            ->when($proposalId, fn ($q) => $q->whereKey($proposalId))
            ->with(['office:id,name,code', 'revisions'])
            ->get();

        $path = $this->catalog->archive($proposals);

        $label = match (true) {
            $proposalId !== null => 'proposal '.($proposals->first()?->title ?? "#{$proposalId}"),
            default => trim(implode(' ', array_filter([
                $filters['year'] ?? 'all years',
                match ($filters['office_id']) {
                    null => null,
                    0 => 'no office',
                    default => Office::find($filters['office_id'])?->code ?? "office {$filters['office_id']}",
                },
                $filters['status'] ?? null,
            ]))),
        };
        Audit::log('files_exported', "Downloaded proposal files as ZIP ({$label}, {$proposals->count()} proposal(s))", $proposalId ? $proposals->first() : null);

        $name = 'WGAD-files-'.Str::slug($label).'-'.now()->format('Ymd-His').'.zip';

        return response()->download($path, $name, ['Content-Type' => 'application/zip'])->deleteFileAfterSend();
    }

    /**
     * @return array{year: int|null, office_id: int|null, status: string|null, search: string|null}
     */
    private function filters(Request $request): array
    {
        $validated = $request->validate([
            'year' => ['nullable', 'integer', 'min:2000', 'max:2100'],
            'office_id' => ['nullable', 'integer', 'min:0'],
            'status' => ['nullable', Rule::enum(ProposalStatus::class)],
            'search' => ['nullable', 'string', 'max:100'],
            'proposal_id' => ['nullable', 'integer'],
        ]);

        return [
            'year' => isset($validated['year']) ? (int) $validated['year'] : null,
            'office_id' => isset($validated['office_id']) ? (int) $validated['office_id'] : null,
            'status' => $validated['status'] ?? null,
            'search' => $validated['search'] ?? null,
        ];
    }
}
