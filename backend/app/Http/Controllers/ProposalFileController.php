<?php

namespace App\Http\Controllers;

use App\Models\Proposal;
use App\Models\ProposalRevision;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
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
     * The document of an earlier revision (the route only binds revisions of this proposal).
     */
    public function revisionFile(Proposal $proposal, ProposalRevision $revision): StreamedResponse
    {
        Gate::authorize('view', $proposal);

        return $this->document($revision->file_path, $revision->original_filename, $revision->mime_type);
    }

    public function revisionGraded(Proposal $proposal, ProposalRevision $revision): StreamedResponse
    {
        Gate::authorize('view', $proposal);
        abort_if($revision->graded_excel_path === null, 404);

        return $this->workbook($revision->graded_excel_path, $revision->title, "rev{$revision->revision}");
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

        return Storage::disk('local')->download($path, 'GAD-Score-'.Str::slug(Str::limit($title, 60, '')).'-'.$revision.'.xlsx');
    }
}
