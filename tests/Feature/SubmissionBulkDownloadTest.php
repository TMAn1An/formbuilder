<?php

namespace TMAn1An\FormBuilder\Tests\Feature;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use PhpOffice\PhpSpreadsheet\IOFactory;
use TMAn1An\FormBuilder\Models\Form;
use TMAn1An\FormBuilder\Models\FormSubmission;
use TMAn1An\FormBuilder\Services\Forms\FormSubmissionExportService;
use TMAn1An\FormBuilder\Tests\BuildsForms;
use TMAn1An\FormBuilder\Tests\Fixtures\User;
use TMAn1An\FormBuilder\Tests\TestCase;
use ZipArchive;

/**
 * Submissions list: rows per page (remembered), the package's own pagination
 * links, bulk download of ticked / all submissions as Excel or ZIP (with
 * images) under a typed or random file name, and the detail page's
 * newer/older navigation. See docs/FORMS.md §Bulk download.
 */
class SubmissionBulkDownloadTest extends TestCase
{
    use BuildsForms;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
    }

    private function memberForm(User $admin): Form
    {
        return $this->publishedForm($admin, [
            $this->fieldDef('text', 'full_name', 'Full Name', ['required' => true]),
            $this->fieldDef('image', 'photo', 'Photo'),
        ]);
    }

    /** @return list<int> submission ids, oldest first */
    private function submitMany(Form $form, int $count, bool $withPhoto = false): array
    {
        $ids = [];
        for ($i = 1; $i <= $count; $i++) {
            $data = ['full_name' => "Member {$i}"];
            if ($withPhoto) {
                $data['photo'] = UploadedFile::fake()->image("photo{$i}.jpg", 40, 40);
            }
            $this->post("/forms/{$form->slug}", $data)->assertSessionHasNoErrors();
            $ids[] = FormSubmission::query()->latest('id')->value('id');
        }

        return $ids;
    }

    /** @return list<list<string|null>> */
    private function xlsxRows(string $path): array
    {
        return IOFactory::load($path)->getActiveSheet()->toArray(null, false, false);
    }

    private function downloadedPath($response): string
    {
        $copy = tempnam(sys_get_temp_dir(), 'fb-dl-test');
        copy($response->baseResponse->getFile()->getPathname(), $copy);

        return $copy;
    }

    public function test_rows_per_page_can_be_chosen_including_all_and_is_remembered(): void
    {
        $admin = User::factory()->create();
        $form = $this->memberForm($admin);
        $this->submitMany($form, 30);
        $url = "/admin/forms/{$form->id}/submissions";

        $this->actingAs($admin)->get($url)->assertOk()
            ->assertSee('Showing <strong>1</strong>&ndash;<strong>25</strong>', false)
            ->assertSee('?page=2', false)
            ->assertDontSee('<svg', false); // no Tailwind-only SVG arrows

        $this->get($url.'?per_page=all')->assertOk()
            ->assertSee('Member 1<', false)
            ->assertSee('Member 30<', false)
            ->assertSee('<option value="all" selected>All (30)</option>', false)
            ->assertDontSee('?page=2', false);

        // Remembered for the next visit without the query string.
        $this->get($url)->assertOk()->assertSee('Showing <strong>1</strong>&ndash;<strong>30</strong>', false);

        // Unknown values fall back to the remembered choice / 25; links keep per_page.
        $this->get($url.'?per_page=7')->assertOk()->assertSee('Showing <strong>1</strong>&ndash;<strong>30</strong>', false);
        $this->get($url.'?per_page=25')->assertOk()->assertSee('per_page=25&amp;page=2', false);
    }

    public function test_download_selected_as_excel_with_a_typed_name(): void
    {
        $admin = User::factory()->create();
        $form = $this->memberForm($admin);
        [$first, , $third] = $this->submitMany($form, 3);

        $response = $this->actingAs($admin)->post("/admin/forms/{$form->id}/submissions/download", [
            'scope' => 'selected', 'ids' => [$first, $third], 'format' => 'xlsx', 'filename' => 'GM recruitment / Dec.xlsx',
        ])->assertOk();

        $response->assertHeader('content-type', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
        $this->assertStringContainsString('filename="GM recruitment - Dec.xlsx"', $response->headers->get('content-disposition'));

        $rows = $this->xlsxRows($this->downloadedPath($response));
        $this->assertCount(3, $rows);
        $this->assertSame(['Member 1', 'Member 3'], [$rows[1][3], $rows[2][3]]);
    }

    public function test_download_all_without_a_name_gets_a_random_name(): void
    {
        $admin = User::factory()->create();
        $form = $this->memberForm($admin);
        $this->submitMany($form, 4);

        $first = $this->actingAs($admin)->post("/admin/forms/{$form->id}/submissions/download", ['scope' => 'all', 'format' => 'xlsx', 'filename' => ''])->assertOk();
        $second = $this->post("/admin/forms/{$form->id}/submissions/download", ['scope' => 'all', 'format' => 'xlsx'])->assertOk();

        $pattern = '/filename="?'.preg_quote($form->slug, '/').'-\d{4}-\d{2}-\d{2}-[a-z0-9]{8}\.xlsx"?/';
        $this->assertMatchesRegularExpression($pattern, $first->headers->get('content-disposition'));
        $this->assertMatchesRegularExpression($pattern, $second->headers->get('content-disposition'));
        $this->assertNotSame($first->headers->get('content-disposition'), $second->headers->get('content-disposition'));

        $this->assertCount(5, $this->xlsxRows($this->downloadedPath($first)));
    }

    public function test_download_names_are_cleaned(): void
    {
        $exporter = app(FormSubmissionExportService::class);
        $form = $this->memberForm(User::factory()->create());

        $this->assertSame('সদস্য তালিকা 2026.zip', $exporter->downloadName($form, '  সদস্য তালিকা 2026 ', 'zip'));
        $this->assertSame('etc-passwd.xlsx', $exporter->downloadName($form, '../../etc/passwd', 'xlsx'));
        $this->assertSame('report.xlsx', $exporter->downloadName($form, 'report.XLSX', 'xlsx'));
        $this->assertMatchesRegularExpression('/-[a-z0-9]{8}\.xlsx$/', $exporter->downloadName($form, '///', 'xlsx'));
    }

    public function test_zip_download_contains_the_workbook_and_the_images(): void
    {
        $admin = User::factory()->create();
        $form = $this->memberForm($admin);
        [$a, $b] = $this->submitMany($form, 2, withPhoto: true);

        $response = $this->actingAs($admin)->post("/admin/forms/{$form->id}/submissions/download", [
            'scope' => 'selected', 'ids' => [$b], 'format' => 'zip', 'filename' => 'photos',
        ])->assertOk();
        $response->assertHeader('content-type', 'application/zip');
        $this->assertStringContainsString('filename=photos.zip', $response->headers->get('content-disposition'));

        $zip = new ZipArchive;
        $this->assertTrue($zip->open($this->downloadedPath($response)));
        $names = [];
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $names[] = $zip->getNameIndex($i);
        }
        sort($names);
        $this->assertSame(["images/{$b}-member-2-photo.jpg", 'photos.xlsx'], $names, 'Only the ticked submission\'s image.');

        $workbook = tempnam(sys_get_temp_dir(), 'fb-zip-xlsx').'.xlsx';
        file_put_contents($workbook, $zip->getFromName('photos.xlsx'));
        $rows = $this->xlsxRows($workbook);
        $this->assertSame(['Member 2', "images/{$b}-member-2-photo.jpg"], [$rows[1][3], $rows[1][4]], 'Image cell points inside the ZIP.');
        $this->assertNotFalse(@imagecreatefromstring($zip->getFromName("images/{$b}-member-2-photo.jpg")));
        $zip->close();
    }

    public function test_ids_of_other_forms_are_ignored_and_selection_is_required(): void
    {
        $admin = User::factory()->create();
        $form = $this->memberForm($admin);
        $other = $this->publishedForm($admin, [$this->fieldDef('text', 'full_name', 'Full Name')], ['name' => 'Other form']);
        [$mine] = $this->submitMany($form, 1);
        [$theirs] = $this->submitMany($other, 1);

        $url = "/admin/forms/{$form->id}/submissions/download";
        $this->actingAs($admin)->from("/admin/forms/{$form->id}/submissions")
            ->post($url, ['scope' => 'selected', 'ids' => [$theirs], 'format' => 'xlsx'])
            ->assertRedirect("/admin/forms/{$form->id}/submissions")->assertSessionHasErrors('ids');
        $this->post($url, ['scope' => 'selected', 'format' => 'xlsx'])->assertSessionHasErrors('ids');
        $this->post($url, ['scope' => 'all', 'format' => 'pdf'])->assertSessionHasErrors('format');

        $rows = $this->xlsxRows($this->downloadedPath(
            $this->post($url, ['scope' => 'selected', 'ids' => [$mine, $theirs], 'format' => 'xlsx'])->assertOk()
        ));
        $this->assertCount(2, $rows);
        $this->assertSame((string) $mine, (string) $rows[1][0]);
    }

    public function test_download_needs_a_signed_in_admin_and_csrf_protected_post(): void
    {
        $admin = User::factory()->create();
        $form = $this->memberForm($admin);
        $this->submitMany($form, 1);

        $this->post("/admin/forms/{$form->id}/submissions/download", ['scope' => 'all', 'format' => 'xlsx'])->assertRedirect('/login');
        // GET never downloads (it reads as "show submission 'download'", which does not exist).
        $this->actingAs($admin)->get("/admin/forms/{$form->id}/submissions/download")->assertNotFound();
    }

    public function test_list_shows_checkboxes_and_the_download_dialog(): void
    {
        $admin = User::factory()->create();
        $form = $this->memberForm($admin);
        [$id] = $this->submitMany($form, 1);

        $this->actingAs($admin)->get("/admin/forms/{$form->id}/submissions")->assertOk()
            ->assertSee('data-fba-select-page', false)
            ->assertSee('value="'.$id.'" data-fba-select-row', false)
            ->assertSee('action="http://localhost/admin/forms/'.$form->id.'/submissions/download"', false)
            ->assertSee('name="filename"', false)
            ->assertSee('Download all (1)');
    }

    public function test_detail_page_links_to_newer_and_older_submissions(): void
    {
        $admin = User::factory()->create();
        $form = $this->memberForm($admin);
        [$a, $b, $c] = $this->submitMany($form, 3);
        // Same timestamp for all three: order falls back to id (newest first).
        FormSubmission::query()->update(['submitted_at' => now()]);
        $base = "/admin/forms/{$form->id}/submissions";

        $this->actingAs($admin)->get("{$base}/{$b}")->assertOk()
            ->assertSee('2 of 3')
            ->assertSee('href="http://localhost'.$base.'/'.$c.'" class="fba-btn fba-btn--ghost fba-btn--sm" rel="prev"', false)
            ->assertSee('href="http://localhost'.$base.'/'.$a.'" class="fba-btn fba-btn--ghost fba-btn--sm" rel="next"', false)
            ->assertSee('Member 2');

        $this->get("{$base}/{$c}")->assertOk()->assertSee('1 of 3')->assertDontSee('rel="prev"', false);
        $this->get("{$base}/{$a}")->assertOk()->assertSee('3 of 3')->assertDontSee('rel="next"', false);
    }

    public function test_detail_page_renders_answers_by_type_without_raw_html(): void
    {
        $admin = User::factory()->create();
        $form = $this->publishedForm($admin, [
            $this->fieldDef('text', 'full_name', 'Full Name'),
            $this->fieldDef('email', 'email', 'Email'),
            $this->fieldDef('checkbox_group', 'interests', 'Interests', ['settings' => ['options' => [['label' => 'Robotics', 'value' => 'r'], ['label' => 'AI', 'value' => 'a']]]]),
            $this->fieldDef('long_text', 'about', 'About'),
        ]);
        $this->post("/forms/{$form->slug}", ['full_name' => '<b>Rafi</b>', 'email' => 'rafi@example.com', 'interests' => ['r', 'a']])->assertSessionHasNoErrors();
        $id = FormSubmission::query()->value('id');

        $this->actingAs($admin)->get("/admin/forms/{$form->id}/submissions/{$id}")->assertOk()
            ->assertSee('&lt;b&gt;Rafi&lt;/b&gt;', false)
            ->assertDontSee('<b>Rafi</b>', false)
            ->assertSee('<a href="mailto:rafi@example.com">rafi@example.com</a>', false)
            ->assertSee('<li>Robotics</li><li>AI</li>', false)
            ->assertSee('No answer')
            ->assertSee('3 of 4 fields');
    }
}
