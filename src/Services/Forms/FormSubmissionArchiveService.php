<?php

namespace TMAn1An\FormBuilder\Services\Forms;

use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use TMAn1An\FormBuilder\Models\Form;
use TMAn1An\FormBuilder\Models\FormSubmission;
use TMAn1An\FormBuilder\Models\FormSubmissionFile;
use TMAn1An\FormBuilder\Models\FormSubmissionValue;
use ZipArchive;

/**
 * Bulk download as a ZIP: the Excel workbook (same columns as the Excel
 * export) plus every uploaded image of the chosen submissions, in
 * `images/`. Image cells in that workbook hold the image's path inside the
 * ZIP instead of the admin URL, so each row points at its own pictures.
 * See docs/FORMS.md §Bulk download.
 *
 * Image names: `{submission id}-{first summary answer}-{field key}.{ext}`
 * (e.g. `64-oishi-khan-professional_image.jpg`), generic for every form.
 * Each image is copied from the storage disk to a temp file by stream and
 * added by path, so memory use does not grow with the number of images.
 */
class FormSubmissionArchiveService
{
    private const CHUNK = 200;

    public function __construct(
        private readonly FormSubmissionExportService $exporter,
        private readonly FormSubmissionService $submissions,
    ) {}

    /**
     * Builds the ZIP in a temp file and returns its path.
     *
     * @param  list<int>|null  $submissionIds  null = every submission of the form
     */
    public function archive(Form $form, ?array $submissionIds, string $workbookName): string
    {
        $labelField = $this->submissions->summaryFields($form)->first();
        $imagePaths = $this->imagePaths($form, $submissionIds, $labelField?->id);

        $workbook = $this->exporter->export($form, $submissionIds,
            fn (FormSubmissionValue $value, FormSubmission $submission) => $imagePaths[$value->value['file_id'] ?? 0] ?? '');

        $zipPath = tempnam(sys_get_temp_dir(), 'form-zip').'.zip';
        $zip = new ZipArchive;
        if ($zip->open($zipPath, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            @unlink($workbook);
            throw new RuntimeException('Could not create the ZIP file.');
        }

        $temps = [$workbook];
        try {
            $zip->addFile($workbook, $workbookName);

            FormSubmissionFile::query()
                ->whereIn('form_submission_id', $this->submissionQuery($form, $submissionIds)->select('id'))
                ->chunkById(self::CHUNK, function ($files) use ($zip, $imagePaths, &$temps) {
                    foreach ($files as $file) {
                        $temp = isset($imagePaths[$file->id]) ? $this->copyToTemp($file) : null;
                        if ($temp !== null) {
                            $temps[] = $temp;
                            $zip->addFile($temp, $imagePaths[$file->id]);
                        }
                    }
                });

            $zip->close();
        } finally {
            foreach ($temps as $temp) {
                @unlink($temp);
            }
        }

        return $zipPath;
    }

    /**
     * file id => path inside the ZIP, for every image of the chosen
     * submissions.
     *
     * @param  list<int>|null  $submissionIds
     * @return array<int, string>
     */
    private function imagePaths(Form $form, ?array $submissionIds, ?int $labelFieldId): array
    {
        $paths = [];

        $this->submissionQuery($form, $submissionIds)
            ->with(['files', 'values' => fn ($q) => $labelFieldId ? $q->where('form_field_id', $labelFieldId) : $q->whereRaw('1 = 0')])
            ->chunkById(self::CHUNK, function ($submissions) use (&$paths) {
                foreach ($submissions as $submission) {
                    $label = Str::slug(Str::limit((string) $submission->values->first()?->display_value, 40, ''));
                    foreach ($submission->files as $file) {
                        $parts = array_filter([(string) $submission->id, $label, Str::slug($file->field_key, '_')]);
                        $paths[$file->id] = 'images/'.implode('-', $parts).'.'.$this->extension($file);
                    }
                }
            });

        return $paths;
    }

    /** @param  list<int>|null  $submissionIds */
    private function submissionQuery(Form $form, ?array $submissionIds)
    {
        return FormSubmission::query()
            ->where('form_id', $form->id)
            ->when($submissionIds !== null, fn ($q) => $q->whereIn('id', $submissionIds));
    }

    private function extension(FormSubmissionFile $file): string
    {
        return match ($file->mime_type) {
            'image/jpeg' => 'jpg',
            'image/png' => 'png',
            'image/gif' => 'gif',
            'image/webp' => 'webp',
            default => Str::lower(pathinfo($file->original_name, PATHINFO_EXTENSION)) ?: 'bin',
        };
    }

    /** A missing file on disk is skipped (its cell still names where it would be). */
    private function copyToTemp(FormSubmissionFile $file): ?string
    {
        $disk = Storage::disk($file->disk);
        if (! $disk->exists($file->path)) {
            return null;
        }

        $in = $disk->readStream($file->path);
        if ($in === null || $in === false) {
            return null;
        }

        $temp = tempnam(sys_get_temp_dir(), 'form-img');
        $out = fopen($temp, 'wb');
        stream_copy_to_stream($in, $out);
        fclose($out);
        fclose($in);

        return $temp;
    }
}
