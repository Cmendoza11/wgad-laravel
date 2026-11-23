<?php

namespace App\Services\Gad;

use App\Models\Proposal;
use App\Models\ProposalRevision;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use ZipArchive;

/**
 * The admin file manager: every file the system keeps for a proposal, organised as
 * year → college/office → proposal → version → file, without moving anything on disk. Files keep their random
 * names in private storage; this class gives them readable names, the download routes (which still check the
 * ProposalPolicy) and ZIP archives with the same folder layout.
 */
class ProposalFileCatalog
{
    /** A ZIP is built on the server before it is sent: keep one archive within reason for shared hosting. */
    public const MAX_ARCHIVE_FILES = 600;

    public const MAX_ARCHIVE_BYTES = 300 * 1024 * 1024;

    /**
     * Folder tree for the sidebar: years (newest first) with the colleges/offices that submitted in each.
     *
     * @return list<array{year: int, count: int, offices: list<array{id: int|null, name: string, code: string|null, count: int}>}>
     */
    public function folders(): array
    {
        return Proposal::query()
            ->with('office:id,name,code')
            ->get(['id', 'office_id', 'submitted_at', 'created_at'])
            ->groupBy(fn (Proposal $p) => self::year($p))
            ->sortKeysDesc()
            ->map(fn (Collection $inYear, int $year) => [
                'year' => $year,
                'count' => $inYear->count(),
                'offices' => $inYear->groupBy('office_id')
                    ->map(fn (Collection $inOffice) => [
                        'id' => $inOffice->first()->office_id,
                        'name' => $inOffice->first()->office?->name ?? 'No college/office',
                        'code' => $inOffice->first()->office?->code,
                        'count' => $inOffice->count(),
                    ])
                    ->sortBy('name')
                    ->values()
                    ->all(),
            ])
            ->values()
            ->all();
    }

    /**
     * Proposals in one folder (any filter left out means "all").
     *
     * @param  array{year?: int|null, office_id?: int|null, status?: string|null, search?: string|null}  $filters
     * @return Builder<Proposal>
     */
    public function query(array $filters): Builder
    {
        $year = $filters['year'] ?? null;

        return Proposal::query()
            ->when($year, fn (Builder $q) => $q->where(fn (Builder $q) => $q
                ->whereBetween('submitted_at', ["{$year}-01-01 00:00:00", "{$year}-12-31 23:59:59"])
                ->orWhere(fn (Builder $q) => $q->whereNull('submitted_at')->whereBetween('created_at', ["{$year}-01-01 00:00:00", "{$year}-12-31 23:59:59"]))))
            ->when(array_key_exists('office_id', $filters) && $filters['office_id'] !== null, fn (Builder $q) => $filters['office_id'] === 0
                ? $q->whereNull('office_id')
                : $q->where('office_id', $filters['office_id']))
            ->when($filters['status'] ?? null, fn (Builder $q, string $status) => $q->where('status', $status))
            ->when($filters['search'] ?? null, fn (Builder $q, string $term) => $q->where(fn (Builder $q) => $q
                ->where('title', 'like', '%'.addcslashes($term, '%_\\').'%')
                ->orWhereHas('sender', fn (Builder $q) => $q->where('name', 'like', '%'.addcslashes($term, '%_\\').'%'))));
    }

    /**
     * Every version of a proposal, oldest first, with the files kept for it.
     *
     * @return list<array{revision: int, current: bool, submitted_at: mixed, returned_at: mixed, total_score: mixed, rating: mixed, files: list<array{kind: string, label: string, name: string, size: int|null, url: string}>}>
     */
    public function versions(Proposal $proposal): array
    {
        $rescores = [];
        $versions = $proposal->revisions->sortBy([['revision', 'asc'], ['id', 'asc']])->map(function (ProposalRevision $r) use ($proposal, &$rescores) {
            $rescore = $r->kind === ProposalRevision::KIND_RESCORE;
            $count = $rescore ? ($rescores[$r->revision] = ($rescores[$r->revision] ?? 0) + 1) : 0;

            return [
                'revision' => $r->revision,
                // A re-score keeps the revision number; its label keeps the folders in a ZIP apart.
                'label' => $rescore ? "Version {$r->revision} (before re-score {$count})" : "Version {$r->revision}",
                'kind' => $r->kind,
                'reason' => $r->reason,
                'current' => false,
                'submitted_at' => $r->submitted_at,
                'returned_at' => $r->returned_at,
                'total_score' => $r->total_score,
                'rating' => $r->rating,
                'files' => $this->files($proposal, $r),
            ];
        })->values()->all();

        $versions[] = [
            'revision' => $proposal->revision,
            'label' => "Version {$proposal->revision}",
            'kind' => 'current',
            'reason' => null,
            'current' => true,
            'submitted_at' => $proposal->submitted_at,
            'returned_at' => $proposal->returned_at,
            'total_score' => $proposal->total_score,
            'rating' => $proposal->rating,
            'files' => $this->files($proposal),
        ];

        return $versions;
    }

    /**
     * Build a ZIP of the given proposals' files in the year/college/proposal/version layout and return its path
     * (a temporary file; the caller deletes it after sending).
     *
     * @param  Collection<int, Proposal>  $proposals
     *
     * @throws ValidationException when the selection is too large to archive in one go
     */
    public function archive(Collection $proposals): string
    {
        $entries = [];
        $bytes = 0;
        foreach ($proposals as $proposal) {
            $folder = self::folderPath($proposal);
            foreach ($this->versions($proposal) as $version) {
                foreach ($version['files'] as $file) {
                    $entries[] = [$file['path'], "{$folder}/{$version['label']}/{$file['name']}"];
                    $bytes += $file['size'] ?? 0;
                }
            }
        }

        if ($entries === []) {
            throw ValidationException::withMessages(['archive' => 'There are no files to download in this folder.']);
        }
        if (count($entries) > self::MAX_ARCHIVE_FILES || $bytes > self::MAX_ARCHIVE_BYTES) {
            throw ValidationException::withMessages(['archive' => 'This folder is too large for one download. Open a year or a college/office and download that instead.']);
        }

        $zipPath = tempnam(sys_get_temp_dir(), 'wgad-files-');
        $zip = new ZipArchive;
        if ($zip->open($zipPath, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            throw new RuntimeException('Could not create the archive.');
        }
        $disk = Storage::disk('local');
        $used = [];
        foreach ($entries as [$path, $name]) {
            $name = self::uniqueName($name, $used);
            $zip->addFile($disk->path($path), $name);
        }
        $zip->close();

        return $zipPath;
    }

    /**
     * "2026/College of Computer Studies (CCS)/IT DAY 2026 #12": readable, safe for every operating system.
     */
    public static function folderPath(Proposal $proposal): string
    {
        $office = $proposal->office
            ? $proposal->office->name.($proposal->office->code ? " ({$proposal->office->code})" : '')
            : 'No college or office';

        return implode('/', [self::year($proposal), self::safe($office), self::safe(Str::limit($proposal->title, 80, '')).' #'.$proposal->id]);
    }

    /**
     * The files of the current version, or of an earlier one (only files that are really on disk are listed).
     *
     * @return list<array{kind: string, label: string, name: string, size: int|null, url: string, path: string}>
     */
    private function files(Proposal $proposal, ?ProposalRevision $revision = null): array
    {
        $source = $revision ?? $proposal;
        $tag = 'rev'.$source->revision;
        $base = Str::limit(pathinfo((string) $source->original_filename, PATHINFO_FILENAME), 80, '') ?: 'proposal';
        $slug = Str::slug(Str::limit($source->title ?? $proposal->title, 60, ''));
        $route = fn (string $name) => Str::after(route($revision ? "proposals.revisions.{$name}" : "proposals.{$name}", $revision ? [$proposal, $revision] : [$proposal], false), '/api/v1');

        $candidates = [
            ['proposal', 'Proposal document', $source->file_path, self::safe($source->original_filename ?: "{$base}.docx"), $route('file')],
            ['reviewed', 'Reviewed document (GAD comment)', $source->reviewed_docx_path, self::safe("{$base}-GAD-reviewed-{$tag}.docx"), $route('reviewed')],
            ['score_form', 'GAD Score Form', $source->graded_excel_path, "GAD-Score-Form-{$slug}-{$tag}.xlsx", $route('graded')],
        ];

        $disk = Storage::disk('local');
        $files = [];
        foreach ($candidates as [$kind, $label, $path, $name, $url]) {
            if ($path && $disk->exists($path)) {
                $files[] = ['kind' => $kind, 'label' => $label, 'name' => $name, 'size' => $disk->size($path), 'url' => $url, 'path' => $path];
            }
        }

        return $files;
    }

    private static function year(Proposal $proposal): int
    {
        return (int) ($proposal->submitted_at ?? $proposal->created_at)->format('Y');
    }

    /**
     * File and folder names without characters Windows, macOS or Linux refuse (or that could climb out of a folder).
     */
    private static function safe(string $name): string
    {
        $clean = trim(preg_replace('/[\\\\\/:*?"<>|\x00-\x1F]+/', '-', $name) ?? '', ' .-');

        return $clean !== '' ? $clean : 'file';
    }

    /**
     * @param  array<string, true>  $used
     */
    private static function uniqueName(string $name, array &$used): string
    {
        $candidate = $name;
        for ($i = 2; isset($used[strtolower($candidate)]); $i++) {
            $candidate = preg_replace('/(\.[^.\/]+)?$/', " ({$i})$1", $name, 1);
        }
        $used[strtolower($candidate)] = true;

        return $candidate;
    }
}
