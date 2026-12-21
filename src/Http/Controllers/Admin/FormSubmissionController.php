<?php

namespace TMAn1An\FormBuilder\Http\Controllers\Admin;

use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;
use TMAn1An\FormBuilder\Contracts\AuditLogger;
use TMAn1An\FormBuilder\Enums\AuditEvent;
use TMAn1An\FormBuilder\Http\Controllers\Controller;
use TMAn1An\FormBuilder\Models\Form;
use TMAn1An\FormBuilder\Models\FormField;
use TMAn1An\FormBuilder\Models\FormSubmission;
use TMAn1An\FormBuilder\Models\FormSubmissionFile;
use TMAn1An\FormBuilder\Services\Forms\FormSubmissionArchiveService;
use TMAn1An\FormBuilder\Services\Forms\FormSubmissionExportService;
use TMAn1An\FormBuilder\Services\Forms\FormSubmissionService;

/**
 * Submission views, uploaded-image delivery, Excel export, and admin edit /
 * delete. Editing corrects answers (FormPolicy::editSubmissions); deleting
 * removes a submission for good (FormPolicy::deleteSubmissions -- Super
 * Admin on the IEEE site). Both are written to the host's audit log with
 * the form as subject. The per-form list shows
 * a few summary columns (fields flagged "show in submissions list", else
 * the first three); the full record is on the detail page. The list
 * shows 25 / 50 / 100 / 250 / 500 / all rows per page (remembered in the
 * session), and rows can be ticked for a bulk download (Excel or ZIP with
 * images) under a name the admin types or a random one.
 */
class FormSubmissionController extends Controller
{
    /** Rows-per-page choices of the submissions list; 'all' = one page. */
    public const PER_PAGE_OPTIONS = [25, 50, 100, 250, 500, 'all'];

    private const PER_PAGE_SESSION_KEY = 'formbuilder.submissions_per_page';

    public function overview(): View
    {
        $this->authorize('viewAny', Form::class);

        return view('formbuilder::admin.forms.submissions.overview', [
            'forms' => Form::query()
                ->withCount('submissions')
                ->withMax('submissions', 'submitted_at')
                ->orderByDesc('submissions_max_submitted_at')
                ->orderBy('name')
                ->paginate(30),
        ]);
    }

    public function index(Request $request, Form $form, FormSubmissionService $service): View
    {
        $this->authorize('viewSubmissions', $form);

        $perPage = $this->perPage($request);
        $summaryFields = $service->summaryFields($form);
        $submissions = $form->submissions()
            ->with(['submitter', 'values' => fn ($q) => $q->whereIn('form_field_id', $summaryFields->pluck('id'))])
            ->latest('submitted_at')
            ->latest('id')
            ->paginate($perPage === 'all' ? max(1, $form->submissions()->count()) : $perPage)
            ->withQueryString();

        return view('formbuilder::admin.forms.submissions.index', [
            'form' => $form,
            'summaryFields' => $summaryFields,
            'submissions' => $submissions,
            'perPage' => $perPage,
            'perPageOptions' => self::PER_PAGE_OPTIONS,
            'rows' => $submissions->getCollection()->map(fn (FormSubmission $submission) => [
                'submission' => $submission,
                'cells' => $summaryFields->map(
                    fn (FormField $field) => $submission->values->firstWhere('form_field_id', $field->id)?->display_value
                )->all(),
            ]),
        ]);
    }

    public function show(Form $form, FormSubmission $submission): View
    {
        $this->authorize('viewSubmissions', $form);

        return view('formbuilder::admin.forms.submissions.show', [
            'form' => $form,
            'submission' => $submission->load(['values', 'files', 'submitter']),
            // Shown alongside the snapshot label when the field was renamed/archived since.
            'currentFields' => $form->fields()->get()->keyBy('id'),
            // Neighbours in the list's order (newest first), for "Newer" / "Older".
            'newer' => $this->neighbour($form, $submission, newer: true),
            'older' => $this->neighbour($form, $submission, newer: false),
            'position' => $form->submissions()
                ->where(fn ($q) => $q->where('submitted_at', '>', $submission->submitted_at)
                    ->orWhere(fn ($q) => $q->where('submitted_at', $submission->submitted_at)->where('id', '>', $submission->id)))
                ->count() + 1,
            'total' => $form->submissions()->count(),
        ]);
    }

    public function edit(Form $form, FormSubmission $submission, FormSubmissionService $submissions): View
    {
        $this->authorize('editSubmissions', $form);
        $submission->load(['values', 'files']);

        return view('formbuilder::admin.forms.submissions.edit', [
            'form' => $form,
            'submission' => $submission,
            'fields' => $submissions->editableFields($form),
            'current' => $submission->values->keyBy('field_key')->map(fn ($v) => $v->value)->all(),
            // Answers that can't be changed here (images, hidden/read-only, removed fields).
            'readOnly' => $submission->values->reject(
                fn ($v) => $submissions->editableFields($form)->pluck('key')->contains($v->field_key)
            )->values(),
        ]);
    }

    public function update(Request $request, Form $form, FormSubmission $submission, FormSubmissionService $submissions, AuditLogger $audit): RedirectResponse
    {
        $this->authorize('editSubmissions', $form);

        $changed = $submissions->update($submission, $request->except(['_token', '_method']), $request->user());

        if ($changed !== []) {
            $audit->record(AuditEvent::SubmissionUpdated, $form, $request->user(),
                "Edited submission #{$submission->id} of form \"{$form->name}\".",
                ['submission_id' => $submission->id, 'fields' => $changed]);
        }

        return redirect()->to($this->fb()->admin('forms.submissions.show', [$form, $submission]))
            ->with('status', $changed === [] ? 'Nothing changed.' : 'Submission updated ('.count($changed).' '.(count($changed) === 1 ? 'answer' : 'answers').').');
    }

    public function destroy(Request $request, Form $form, FormSubmission $submission, FormSubmissionService $submissions, AuditLogger $audit): RedirectResponse
    {
        $this->authorize('deleteSubmissions', $form);

        $id = $submission->id;
        $submittedAt = $submission->submitted_at?->toIso8601String();
        $submissions->delete($submission);
        $audit->record(AuditEvent::SubmissionDeleted, $form, $request->user(),
            "Deleted submission #{$id} of form \"{$form->name}\".",
            ['submission_id' => $id, 'submitted_at' => $submittedAt]);

        return redirect()->to($this->fb()->admin('forms.submissions.index', $form))
            ->with('status', "Submission #{$id} deleted.");
    }

    /**
     * An uploaded image, only for signed-in admins (route is behind the admin
     * middleware + this policy check; scopeBindings ties file -> submission
     * -> form). Served with the stored, server-detected image MIME type and
     * nosniff, so it can never be interpreted as HTML/script.
     */
    public function file(Request $request, Form $form, FormSubmission $submission, FormSubmissionFile $file): StreamedResponse
    {
        $this->authorize('viewSubmissions', $form);

        $disk = Storage::disk($file->disk);
        abort_unless($disk->exists($file->path), 404);

        $disposition = $request->boolean('download') ? 'attachment' : 'inline';
        $filename = preg_replace('/[^A-Za-z0-9._-]+/', '_', $file->original_name) ?: 'image';

        return $disk->response($file->path, $filename, [
            'Content-Type' => $file->mime_type,
            'X-Content-Type-Options' => 'nosniff',
            'Content-Security-Policy' => "default-src 'none'; img-src 'self'; style-src 'unsafe-inline'",
            'Cache-Control' => 'private, max-age=600',
        ], $disposition);
    }

    public function export(Form $form, FormSubmissionExportService $exporter): BinaryFileResponse
    {
        $this->authorize('export', $form);

        return response()
            ->download($exporter->export($form), $exporter->filename($form), [
                'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            ])
            ->deleteFileAfterSend();
    }

    /**
     * Bulk download: the ticked submissions (`scope=selected`, `ids[]`) or
     * every submission (`scope=all`), as an Excel workbook (`format=xlsx`)
     * or a ZIP of that workbook plus the uploaded images (`format=zip`).
     * `filename` is optional; left empty, a random name is generated
     * (FormSubmissionExportService::downloadName). Ids of other forms are
     * ignored. POST (not GET) so hundreds of ids never hit a URL limit.
     */
    public function download(Request $request, Form $form, FormSubmissionExportService $exporter, FormSubmissionArchiveService $archiver): BinaryFileResponse|RedirectResponse
    {
        $this->authorize('export', $form);

        $data = $request->validate([
            'scope' => ['required', 'in:selected,all'],
            'ids' => ['required_if:scope,selected', 'array'],
            'ids.*' => ['integer'],
            'format' => ['required', 'in:xlsx,zip'],
            'filename' => ['nullable', 'string', 'max:150'],
        ], [
            'ids.required_if' => 'Tick at least one submission to download, or choose "All submissions".',
        ]);

        $ids = null;
        if ($data['scope'] === 'selected') {
            $ids = $form->submissions()->whereIn('id', array_map('intval', $data['ids']))->pluck('id')->all();
            if ($ids === []) {
                return back()->withErrors(['ids' => 'None of the ticked submissions belong to this form any more.']);
            }
        }

        @set_time_limit(300);

        if ($data['format'] === 'zip') {
            $name = $exporter->downloadName($form, $data['filename'] ?? null, 'zip');

            return response()
                ->download($archiver->archive($form, $ids, pathinfo($name, PATHINFO_FILENAME).'.xlsx'), $name, [
                    'Content-Type' => 'application/zip',
                ])
                ->deleteFileAfterSend();
        }

        return response()
            ->download($exporter->export($form, $ids), $exporter->downloadName($form, $data['filename'] ?? null, 'xlsx'), [
                'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            ])
            ->deleteFileAfterSend();
    }

    /** `?per_page=` (25…500 or "all"), else the admin's last choice, else 25. */
    private function perPage(Request $request): int|string
    {
        $allowed = array_map('strval', self::PER_PAGE_OPTIONS);
        $requested = (string) $request->query('per_page', '');

        if (in_array($requested, $allowed, true)) {
            $request->session()->put(self::PER_PAGE_SESSION_KEY, $requested);
        } else {
            $requested = (string) $request->session()->get(self::PER_PAGE_SESSION_KEY, '25');
            if (! in_array($requested, $allowed, true)) {
                $requested = '25';
            }
        }

        return $requested === 'all' ? 'all' : (int) $requested;
    }

    private function neighbour(Form $form, FormSubmission $submission, bool $newer): ?FormSubmission
    {
        $op = $newer ? '>' : '<';
        $dir = $newer ? 'asc' : 'desc';

        return $form->submissions()
            ->where(fn ($q) => $q->where('submitted_at', $op, $submission->submitted_at)
                ->orWhere(fn ($q) => $q->where('submitted_at', $submission->submitted_at)->where('id', $op, $submission->id)))
            ->orderBy('submitted_at', $dir)
            ->orderBy('id', $dir)
            ->first(['id', 'form_id', 'submitted_at']);
    }
}
