<?php

namespace App\Http\Controllers\Sender;

use App\Enums\ProposalStatus;
use App\Enums\Role;
use App\Http\Controllers\Controller;
use App\Models\Office;
use App\Models\Proposal;
use App\Models\User;
use App\Notifications\WorkflowNotification;
use App\Rules\ValidDocx;
use App\Services\Gad\ProposalReviser;
use App\Support\Audit;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class ProposalController extends Controller
{
    private const MAX_BUDGET = 999999999999.99;

    public function index(Request $request): JsonResponse
    {
        $proposals = $request->user()->submittedProposals()
            ->with(['scorer:id,name', 'office:id,name,code', 'revisions.scorer:id,name'])
            ->latest('submitted_at')
            ->latest('id')
            ->get();

        $counts = $proposals->countBy(fn ($p) => $p->status->value);

        return response()->json([
            'proposals' => $proposals,
            'stats' => [
                'total' => $proposals->count(),
                'pending' => $counts->get(ProposalStatus::Pending->value, 0),
                'now_grading' => $counts->get(ProposalStatus::NowGrading->value, 0),
                'finished' => $counts->get(ProposalStatus::Finished->value, 0),
            ],
            'offices' => Office::active()->get(['id', 'name', 'code']),
            'defaultOfficeId' => $request->user()->office_id,
            'maxUploadKb' => config('wgad.max_upload_kb'),
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'title' => ['required', 'string', 'max:255'],
            'office_id' => ['required', Rule::exists('offices', 'id')->where('is_active', true)],
            'budget' => ['required', 'numeric', 'min:0', 'max:'.self::MAX_BUDGET],
            'file' => $this->fileRules(),
        ], [
            ...$this->fileMessages(),
            'office_id.required' => 'Select the college or office this proposal is filed under.',
            'office_id.exists' => 'Select an active college or office.',
        ]);

        $proposal = $request->user()->submittedProposals()->create([
            'title' => $validated['title'],
            'office_id' => $validated['office_id'],
            'budget' => round((float) $validated['budget'], 2),
            'status' => ProposalStatus::Pending,
            'submitted_at' => now(),
            ...$this->storeDocument($validated['file']),
        ]);

        Audit::log('proposal_submitted', "Proposal '{$proposal->title}' submitted", $proposal);

        Notification::send(
            User::where('role', Role::Admin)->where('is_active', true)->get(),
            new WorkflowNotification(
                'New proposal submitted',
                "{$request->user()->name} submitted '{$proposal->title}'. Assign a scorer to begin grading.",
                $proposal,
                '/admin/proposals?status=pending',
            ),
        );

        return response()->json(['message' => 'Proposal submitted. You will be notified once it has been scored.']);
    }

    /**
     * Submit a revised document for a returned proposal; the returned evaluation is kept in its history.
     */
    public function revise(Request $request, Proposal $proposal, ProposalReviser $reviser): JsonResponse
    {
        Gate::authorize('revise', $proposal);

        $validated = $request->validate([
            'title' => ['sometimes', 'required', 'string', 'max:255'],
            'budget' => ['sometimes', 'required', 'numeric', 'min:0', 'max:'.self::MAX_BUDGET],
            'file' => $this->fileRules(),
        ], $this->fileMessages());

        $reviser->resubmit($proposal, $this->storeDocument($validated['file']), Arr::only($validated, ['title', 'budget']), $request->user());

        return response()->json([
            'message' => "Revision {$proposal->revision} submitted. You will be notified once it has been scored again.",
        ]);
    }

    /**
     * Withdraw a proposal that no scorer has been assigned to yet.
     */
    public function destroy(Proposal $proposal): JsonResponse
    {
        Gate::authorize('withdraw', $proposal);

        $proposal->delete();
        Audit::log('proposal_withdrawn', "Proposal '{$proposal->title}' withdrawn by the proponent", $proposal);

        return response()->json(['message' => "'{$proposal->title}' was withdrawn."]);
    }

    /**
     * .docx only: the AI scorer and the section viewer need the document's text.
     *
     * @return list<mixed>
     */
    private function fileRules(): array
    {
        return ['required', 'file', 'mimes:docx', 'max:'.config('wgad.max_upload_kb'), new ValidDocx];
    }

    /**
     * @return array<string, string>
     */
    private function fileMessages(): array
    {
        return [
            'file.mimes' => 'Only Word .docx files are accepted. Save PDF or .doc files as .docx first.',
        ];
    }

    /**
     * Store an uploaded proposal on the private disk under a random name.
     *
     * @return array{file_path: string, original_filename: string, mime_type: string, file_size: int}
     */
    private function storeDocument(UploadedFile $file): array
    {
        return [
            'file_path' => $file->store('proposals/'.now()->format('Y/m'), 'local'),
            // Browsers may send a full path; keep only the name, short enough for the column.
            'original_filename' => Str::limit(basename(str_replace('\\', '/', $file->getClientOriginalName())), 200, ''),
            'mime_type' => $file->getMimeType() ?? 'application/octet-stream',
            'file_size' => (int) $file->getSize(),
        ];
    }
}
