<?php

namespace App\Http\Controllers\Sender;

use App\Enums\ProposalStage;
use App\Enums\ProposalStatus;
use App\Http\Controllers\Controller;
use App\Models\Office;
use App\Models\Proposal;
use App\Services\Gad\ProposalAutofill;
use App\Services\Gad\ProposalGrader;
use App\Services\Gad\ProposalProgress;
use App\Services\Gad\ProposalReviser;
use App\Services\Gad\ProposalSubmission;
use App\Services\Gad\ScorerAssignment;
use App\Support\Audit;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use RuntimeException;

class ProposalController extends Controller
{
    public function index(Request $request, ProposalGrader $grader, ProposalProgress $progress): JsonResponse
    {
        $leafCount = $grader->leafCount();
        $proposals = $request->user()->submittedProposals()
            ->with(['scorer:id,name', 'office:id,name,code', 'revisions.scorer:id,name'])
            ->withCount(['scores as scored_items' => fn ($q) => $q->whereNotNull('score')])
            ->latest('submitted_at')
            ->latest('id')
            ->get()
            ->each(function (Proposal $p) use ($leafCount, $progress) {
                $p->setAttribute('stage', ProposalStage::of($p, (int) $p->scored_items, $leafCount)->value);
                $p->setAttribute('progress', $progress->steps($p, (int) $p->scored_items, $leafCount));
                $p->setAttribute('rejection_text', $p->status === ProposalStatus::Rejected
                    ? ScorerAssignment::reasonText($p->rejection_reason, $p->rejection_note)
                    : null);
            });

        $counts = $proposals->countBy(fn ($p) => $p->status->value);

        return response()->json([
            'proposals' => $proposals,
            'stats' => [
                'total' => $proposals->count(),
                'pending' => $counts->get(ProposalStatus::Pending->value, 0),
                'now_grading' => $counts->get(ProposalStatus::NowGrading->value, 0),
                'finished' => $counts->get(ProposalStatus::Finished->value, 0),
                'rejected' => $counts->get(ProposalStatus::Rejected->value, 0),
            ],
            'offices' => Office::active()->get(['id', 'name', 'code']),
            'defaultOfficeId' => $request->user()->office_id,
            'maxUploadKb' => config('wgad.max_upload_kb'),
        ]);
    }

    /**
     * Read the title, college/office and budget out of a proposal the proponent picked, to pre-fill the form.
     * The file gets the same checks as a real submission and is not kept.
     */
    public function autofill(Request $request, ProposalAutofill $autofill): JsonResponse
    {
        $validated = $request->validate(
            ['file' => ['required', ...ProposalSubmission::fileRules()]],
            ['file.mimes' => ProposalSubmission::fileTypeMessage()],
        );

        try {
            $fields = $autofill->read($validated['file']->getRealPath());
        } catch (RuntimeException) {
            $fields = ['title' => null, 'office_id' => null, 'budget' => null, 'sources' => []];
        }

        return response()->json($fields);
    }

    public function store(Request $request, ProposalSubmission $submission): JsonResponse
    {
        $validated = $request->validate([
            'title' => ['required', 'string', 'max:255'],
            'office_id' => ['required', Rule::exists('offices', 'id')->where('is_active', true)],
            'budget' => ['required', 'numeric', 'min:0', 'max:'.ProposalSubmission::MAX_BUDGET],
            'file' => ['required', ...ProposalSubmission::fileRules()],
        ], [
            'file.mimes' => ProposalSubmission::fileTypeMessage(),
            'office_id.required' => 'Select the college or office this proposal is filed under.',
            'office_id.exists' => 'Select an active college or office.',
        ]);

        $submission->submit($request->user(), $validated, $validated['file']);

        return response()->json(['message' => 'Proposal submitted. You will be notified once it has been scored.']);
    }

    /**
     * Submit a revised document for a returned proposal; the returned evaluation is kept in its history.
     */
    public function revise(Request $request, Proposal $proposal, ProposalReviser $reviser, ProposalSubmission $submission): JsonResponse
    {
        Gate::authorize('revise', $proposal);

        $validated = $request->validate([
            'title' => ['sometimes', 'required', 'string', 'max:255'],
            'budget' => ['sometimes', 'required', 'numeric', 'min:0', 'max:'.ProposalSubmission::MAX_BUDGET],
            'file' => ['required', ...ProposalSubmission::fileRules()],
        ], ['file.mimes' => ProposalSubmission::fileTypeMessage()]);

        $reviser->resubmit($proposal, $submission->storeDocument($validated['file']), Arr::only($validated, ['title', 'budget']), $request->user());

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
}
