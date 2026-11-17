<?php

namespace Tests\Feature;

use App\Models\Office;
use App\Models\Proposal;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;
use ZipArchive;

/**
 * Admin → File Manager: every proposal file organised by year → college/office → proposal → version.
 */
class AdminFileManagerTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private Office $ccs;

    private Proposal $proposal;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
        $this->admin = User::factory()->admin()->create();
        $scorer = User::factory()->scorer()->create();
        $this->ccs = Office::factory()->create(['name' => 'College of Computer Studies', 'code' => 'CCS']);

        // Version 1 was returned and revised; version 2 is the current, finished one.
        $this->proposal = Proposal::factory()->finished($scorer)->create([
            'title' => 'IT Day 2026',
            'office_id' => $this->ccs->id,
            'revision' => 2,
            'submitted_at' => '2026-03-10 08:00:00',
            'file_path' => 'proposals/2026/03/current.docx',
            'original_filename' => 'IT-Day-v2.docx',
            'graded_excel_path' => 'graded/current.xlsx',
            'reviewed_docx_path' => 'reviewed/current.docx',
        ]);
        $this->proposal->revisions()->create([
            'revision' => 1,
            'title' => 'IT Day 2026',
            'file_path' => 'proposals/2026/02/first.docx',
            'original_filename' => 'IT-Day-v1.docx',
            'mime_type' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
            'file_size' => 5,
            'graded_excel_path' => 'graded/first.xlsx',
            'scorer_id' => $scorer->id,
            'submitted_at' => '2026-02-01 08:00:00',
        ]);
        foreach (['proposals/2026/03/current.docx', 'graded/current.xlsx', 'reviewed/current.docx', 'proposals/2026/02/first.docx', 'graded/first.xlsx'] as $path) {
            Storage::disk('local')->put($path, "content of {$path}");
        }

        // Another year and another (missing) file: listed under 2025, but without files.
        Proposal::factory()->create(['title' => 'Old Proposal', 'office_id' => $this->ccs->id, 'submitted_at' => '2025-06-01 08:00:00']);
    }

    public function test_only_administrators_open_the_file_manager()
    {
        $this->getJson(route('admin.files.index'))->assertUnauthorized();
        $this->actingAs(User::factory()->scorer()->create())->getJson(route('admin.files.index'))->assertForbidden();
        $this->actingAs(User::factory()->sender()->create())->getJson(route('admin.files.archive', ['year' => 2026]))->assertForbidden();
    }

    public function test_files_are_organised_by_year_office_proposal_and_version()
    {
        $response = $this->actingAs($this->admin)->getJson(route('admin.files.index', ['year' => 2026]))->assertOk();

        $response->assertJsonPath('folders.0.year', 2026)
            ->assertJsonPath('folders.0.offices.0.name', 'College of Computer Studies')
            ->assertJsonPath('folders.1.year', 2025)
            ->assertJsonCount(1, 'proposals.data')
            ->assertJsonPath('proposals.data.0.folder', '2026/College of Computer Studies (CCS)/IT Day 2026 #'.$this->proposal->id)
            ->assertJsonPath('proposals.data.0.versions.0.revision', 1)
            ->assertJsonPath('proposals.data.0.versions.0.files.0.name', 'IT-Day-v1.docx')
            ->assertJsonPath('proposals.data.0.versions.1.current', true);

        $files = collect($response->json('proposals.data.0.versions.1.files'));
        $this->assertSame(['proposal', 'reviewed', 'score_form'], $files->pluck('kind')->all());
        $this->assertSame('/proposals/'.$this->proposal->id.'/file', $files->first()['url']);

        // Where the files really live on the server is never sent to the browser.
        $this->assertStringNotContainsString('current.docx', $response->getContent());
        $this->assertStringNotContainsString('graded/', $response->getContent());
    }

    public function test_a_folder_downloads_as_one_organised_zip_and_is_logged()
    {
        $response = $this->actingAs($this->admin)->get(route('admin.files.archive', ['year' => 2026, 'office_id' => $this->ccs->id]))->assertOk();
        $this->assertStringContainsString('WGAD-files-2026-ccs-', $response->headers->get('content-disposition'));

        $zip = new ZipArchive;
        $this->assertTrue($zip->open($response->getFile()->getPathname()));
        $names = collect(range(0, $zip->numFiles - 1))->map(fn ($i) => $zip->getNameIndex($i))->sort()->values()->all();
        $zip->close();

        $folder = '2026/College of Computer Studies (CCS)/IT Day 2026 #'.$this->proposal->id;
        $this->assertSame([
            "{$folder}/Version 1/GAD-Score-Form-it-day-2026-rev1.xlsx",
            "{$folder}/Version 1/IT-Day-v1.docx",
            "{$folder}/Version 2/GAD-Score-Form-it-day-2026-rev2.xlsx",
            "{$folder}/Version 2/IT-Day-v2-GAD-reviewed-rev2.docx",
            "{$folder}/Version 2/IT-Day-v2.docx",
        ], $names);

        $this->assertDatabaseHas('audit_logs', ['action' => 'files_exported', 'user_id' => $this->admin->id]);
    }

    public function test_an_empty_folder_is_refused_instead_of_an_empty_zip()
    {
        $this->actingAs($this->admin)
            ->getJson(route('admin.files.archive', ['year' => 2025]))
            ->assertJsonValidationErrors('archive');
    }
}
