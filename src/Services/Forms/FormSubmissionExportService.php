<?php

namespace TMAn1An\FormBuilder\Services\Forms;

use Illuminate\Support\Str;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use TMAn1An\FormBuilder\FormBuilder;
use TMAn1An\FormBuilder\Models\Form;
use TMAn1An\FormBuilder\Models\FormSubmission;
use TMAn1An\FormBuilder\Models\FormSubmissionValue;
use TMAn1An\FormBuilder\Support\ExcelFormulaGuard;

/**
 * One submission per row, one field per column. See docs/FORMS.md
 * §Excel export.
 *
 * Column mapping is by `form_field_id`, so a renamed field keeps its
 * column and its old values; the heading is the field's CURRENT label
 * (archived fields are marked). A value whose field no longer exists at
 * all falls back to a column keyed by its stored `field_key`, headed by
 * its stored label snapshot. Cells hold the human-readable
 * `display_value` snapshot, are written as explicit strings (so "0123"
 * stays "0123"), and pass through the project-wide ExcelFormulaGuard.
 *
 * Submissions are read in chunks rather than loaded all at once. A list of
 * submission ids narrows the workbook to those rows (bulk "download
 * selected"); ids of other forms are ignored.
 */
class FormSubmissionExportService
{
    public function __construct(private readonly FormBuilder $fb) {}

    private const CHUNK = 500;

    /**
     * Writes the workbook to a temp file and returns its path. `$imageCell`,
     * when given, writes the cell of an image answer (the ZIP download points
     * it at the image's path inside the archive).
     *
     * @param  list<int>|null  $submissionIds  null = every submission of the form
     * @param  (callable(FormSubmissionValue, FormSubmission): ?string)|null  $imageCell
     */
    public function export(Form $form, ?array $submissionIds = null, ?callable $imageCell = null): string
    {
        $columns = $this->columns($form);

        $spreadsheet = new Spreadsheet;
        $sheet = $spreadsheet->getActiveSheet();
        $sheet->setTitle('Submissions');

        $headings = array_merge(['Submission ID', 'Submitted At', 'Submitted By'], array_column($columns, 'heading'));
        foreach (ExcelFormulaGuard::sanitizeRow($headings) as $i => $heading) {
            $sheet->setCellValueExplicit([$i + 1, 1], (string) $heading, DataType::TYPE_STRING);
        }
        $sheet->getStyle([1, 1, count($headings), 1])->getFont()->setBold(true);
        $sheet->freezePane('A2');

        $row = 2;
        FormSubmission::query()
            ->where('form_id', $form->id)
            ->when($submissionIds !== null, fn ($q) => $q->whereIn('id', $submissionIds))
            ->with(['values', 'submitter:id,name'])
            ->chunkById(self::CHUNK, function ($submissions) use ($sheet, $columns, $form, $imageCell, &$row) {
                foreach ($submissions as $submission) {
                    $byField = $submission->values->keyBy('form_field_id');
                    $byKey = $submission->values->keyBy('field_key');

                    $cells = [
                        (string) $submission->id,
                        $submission->submitted_at->format('Y-m-d H:i:s'),
                        $submission->submitter?->name ?? '',
                    ];
                    foreach ($columns as $column) {
                        /** @var FormSubmissionValue|null $value */
                        $value = $column['field_id'] !== null
                            ? ($byField->get($column['field_id']) ?? $byKey->get($column['key']))
                            : $byKey->get($column['key']);
                        $cells[] = $this->cell($value, $form, $submission, $imageCell);
                    }

                    foreach (ExcelFormulaGuard::sanitizeRow($cells) as $i => $cell) {
                        $sheet->setCellValueExplicit([$i + 1, $row], (string) $cell, DataType::TYPE_STRING);
                    }
                    $row++;
                }
            });

        $path = tempnam(sys_get_temp_dir(), 'form-export').'.xlsx';
        IOFactory::createWriter($spreadsheet, 'Xlsx')->save($path);
        $spreadsheet->disconnectWorksheets();

        return $path;
    }

    /**
     * Image uploads export as the authenticated admin URL of the file --
     * never the image bytes and never a storage path. Opening the link
     * still requires an admin login.
     */
    private function cell(?FormSubmissionValue $value, Form $form, FormSubmission $submission, ?callable $imageCell): string
    {
        $fileId = is_array($value?->value) ? ($value->value['file_id'] ?? null) : null;
        if ($value?->field_type_snapshot === 'image' && $fileId !== null) {
            if ($imageCell !== null) {
                return (string) $imageCell($value, $submission);
            }

            return $this->fb->admin('forms.submissions.file', ['form' => $form->id, 'submission' => $submission->id, 'file' => $fileId]);
        }

        return (string) ($value?->display_value ?? '');
    }

    public function filename(Form $form): string
    {
        return 'form-'.Str::limit($form->slug, 60, '').'-submissions-'.now()->format('Y-m-d').'.xlsx';
    }

    /**
     * The download name for a bulk download: the name the admin typed,
     * cleaned to letters (any script), digits, spaces and . _ - ( ), with a
     * typed extension dropped and ours added. Left empty (or nothing usable
     * left after cleaning), a random name is generated:
     * `{form-slug}-{date}-{8 random characters}`.
     */
    public function downloadName(Form $form, ?string $requested, string $extension): string
    {
        $name = trim((string) $requested);
        $name = (string) preg_replace('/\.(xlsx|xls|csv|zip)$/i', '', $name);
        $name = (string) preg_replace('/[^\pL\pM\pN _.()-]+/u', '-', $name);
        $name = (string) preg_replace(['/\s+/u', '/-{2,}/'], [' ', '-'], $name);
        $name = trim(mb_substr($name, 0, 100), ' .-_');

        if ($name === '') {
            $name = Str::limit($form->slug, 50, '').'-'.now()->format('Y-m-d').'-'.Str::lower(Str::random(8));
        }

        return $name.'.'.$extension;
    }

    /** @return list<array{field_id: int|null, key: string, heading: string}> */
    public function columns(Form $form): array
    {
        $columns = [];
        $knownKeys = [];

        foreach ($form->fields()->get() as $field) {
            if (! $field->type->collectsValue()) {
                continue;
            }
            $columns[] = [
                'field_id' => $field->id,
                'key' => $field->key,
                'heading' => $field->label.($field->is_active ? '' : ' (archived)'),
            ];
            $knownKeys[$field->key] = true;
        }

        // Values whose field row is gone entirely: keep them, keyed by their snapshot.
        $orphans = FormSubmissionValue::query()
            ->whereIn('form_submission_id', FormSubmission::query()->select('id')->where('form_id', $form->id))
            ->whereNull('form_field_id')
            ->orderByDesc('id')
            ->get(['field_key', 'field_label_snapshot'])
            ->unique('field_key'); // newest label snapshot per key

        foreach ($orphans as $orphan) {
            if (! isset($knownKeys[$orphan->field_key])) {
                $columns[] = ['field_id' => null, 'key' => $orphan->field_key, 'heading' => $orphan->field_label_snapshot.' (removed)'];
            }
        }

        // Two fields may share a label; disambiguate headings with the key.
        $counts = array_count_values(array_column($columns, 'heading'));

        return array_map(function (array $column) use ($counts) {
            if ($counts[$column['heading']] > 1) {
                $column['heading'] .= ' ['.$column['key'].']';
            }

            return $column;
        }, $columns);
    }
}
