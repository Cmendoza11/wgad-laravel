<?php

namespace App\Services\Gad;

use App\Enums\ProposalStatus;
use App\Enums\Role;
use App\Models\Proposal;
use App\Models\User;
use App\Notifications\WorkflowNotification;
use App\Rules\ValidDocx;
use App\Support\Audit;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;

/**
 * Submitting a proposal document, shared by the React app (Sender\ProposalController) and the REST API (/api/v1).
 */
class ProposalSubmission
{
    public const MAX_BUDGET = 999999999999.99;

    public function __construct(private ScorerAssignment $assignment) {}

    /**
     * .docx only: the AI scorer and the section viewer need the document's text.
     *
     * @return list<mixed>
     */
    public static function fileRules(): array
    {
        return ['file', 'mimes:docx', 'max:'.config('wgad.max_upload_kb'), new ValidDocx];
    }

    public static function fileTypeMessage(): string
    {
        return 'Only Word .docx files are accepted. Save PDF or .doc files as .docx first.';
    }

    /**
     * Create a proposal for $proponent, hand it to a scorer when automatic assignment is on, and tell the administrators.
     *
     * @param  array{title: string, office_id: int, budget: float|int|string}  $attributes
     */
    public function submit(User $proponent, array $attributes, UploadedFile $file, ?User $submittedBy = null): Proposal
    {
        $proposal = $proponent->submittedProposals()->create([
            'title' => $attributes['title'],
            'office_id' => $attributes['office_id'],
            'budget' => round((float) $attributes['budget'], 2),
            'status' => ProposalStatus::Pending,
            'submitted_at' => now(),
            ...$this->storeDocument($file),
        ]);

        $onBehalf = $submittedBy && $submittedBy->isNot($proponent) ? " on behalf of {$proponent->name}" : '';
        Audit::log('proposal_submitted', "Proposal '{$proposal->title}' submitted{$onBehalf}", $proposal);

        $scorer = $this->assignment->autoAssign($proposal, $submittedBy ?? $proponent);

        Notification::send(
            User::where('role', Role::Admin)->where('is_active', true)->get(),
            new WorkflowNotification(
                'New proposal submitted',
                $scorer
                    ? "{$proponent->name} submitted '{$proposal->title}'. It was sent to {$scorer->name} to accept or reject."
                    : "{$proponent->name} submitted '{$proposal->title}'. Assign a scorer to begin grading.",
                $proposal,
                '/admin/proposals?status=pending',
            ),
        );

        return $proposal;
    }

    /**
     * Store an uploaded proposal on the private disk under a random name.
     *
     * @return array{file_path: string, original_filename: string, mime_type: string, file_size: int}
     */
    public function storeDocument(UploadedFile $file): array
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
