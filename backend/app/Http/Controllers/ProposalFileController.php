<?php

namespace App\Http\Controllers;

use App\Enums\ProposalStatus;
use App\Models\Proposal;
use App\Models\ProposalRevision;
use App\Services\Gad\Ai\AiScoringService;
use App\Services\Gad\ProposalGrader;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Proposal files live on the private disk; every download goes through the policy.
 */
class ProposalFileController extends Controller
{
    public function original(Proposal $proposal): StreamedResponse
    {
        Gate::authorize('view', $proposal);

        return $this->document($proposal->file_path, $proposal->original_filename, $proposal->mime_type);
    }

    public function graded(Proposal $proposal): StreamedResponse
    {
        Gate::authorize('downloadGraded', $proposal);

        return $this->workbook($proposal->graded_excel_path, $proposal->title, "rev{$proposal->revision}");
    }

    /**
     * The GAD Score Form as an Excel file for the GAD office: the one locked in when the proposal was returned,
     * or, while it is still being graded, a copy filled with the scores saved so far.
     */
    public function scoreForm(Proposal $proposal, ProposalGrader $grader, AiScoringService $ai): StreamedResponse|BinaryFileResponse
    {
        Gate::authorize('downloadScoreForm', $proposal);

        if ($proposal->status === ProposalStatus::Finished && $proposal->graded_excel_path !== null) {
            return $this->workbook($proposal->graded_excel_path, $proposal->title, "rev{$proposal->revision}");
        }

        $path = tempnam(sys_get_temp_dir(), 'gadform');
        abort_if($path === false, 500);
        $grader->writeScoreForm($proposal, $path, $ai->recommendations($proposal));

        return response()
            ->download($path, 'GAD-Score-Form-'.Str::slug(Str::limit($proposal->title, 60, ''))."-rev{$proposal->revision}-draft.xlsx")
            ->deleteFileAfterSend();
    }

    /**
     * The proposal with the GAD evaluator's comment written into its "Reviewed and Checked by" block.
     */
    public function reviewed(Proposal $proposal): StreamedResponse
    {
        Gate::authorize('downloadReviewed', $proposal);

        return $this->reviewedDocument($proposal->reviewed_docx_path, $proposal->original_filename, "rev{$proposal->revision}");
    }

    /**
     * The document of an earlier revision (the route only binds revisions of this proposal).
     */
    public function revisionFile(Proposal $proposal, ProposalRevision $revision): StreamedResponse
    {
        Gate::authorize('viewRevision', [$proposal, $revision]);

        return $this->document($revision->file_path, $revision->original_filename, $revision->mime_type);
    }

    public function revisionGraded(Proposal $proposal, ProposalRevision $revision): StreamedResponse
    {
        abort_if($revision->graded_excel_path === null, 404);
        Gate::authorize('downloadRevisionGraded', [$proposal, $revision]);

        return $this->workbook($revision->graded_excel_path, $revision->title, "rev{$revision->revision}");
    }

    public function revisionReviewed(Proposal $proposal, ProposalRevision $revision): StreamedResponse
    {
        Gate::authorize('viewRevision', [$proposal, $revision]);
        abort_if($revision->reviewed_docx_path === null, 404);

        return $this->reviewedDocument($revision->reviewed_docx_path, $revision->original_filename, "rev{$revision->revision}");
    }

    private function document(string $path, string $filename, string $mimeType): StreamedResponse
    {
        abort_unless(Storage::disk('local')->exists($path), 404);

        return Storage::disk('local')->response(
            $path,
            $filename,
            ['Content-Type' => $mimeType],
            request()->boolean('download') ? 'attachment' : 'inline',
        );
    }

    private function workbook(?string $path, string $title, string $revision): StreamedResponse
    {
        abort_unless($path !== null && Storage::disk('local')->exists($path), 404);

        return Storage::disk('local')->download($path, 'GAD-Score-Form-'.Str::slug(Str::limit($title, 60, '')).'-'.$revision.'.xlsx');
    }

    private function reviewedDocument(?string $path, string $originalFilename, string $revision): StreamedResponse
    {
        abort_unless($path !== null && Storage::disk('local')->exists($path), 404);

        $name = Str::limit(pathinfo($originalFilename, PATHINFO_FILENAME), 80, '');

        return Storage::disk('local')->download(
            $path,
            "{$name}-GAD-reviewed-{$revision}.docx",
            ['Content-Type' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document'],
        );
    }
}
