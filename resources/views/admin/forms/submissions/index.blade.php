@php
  $total = $submissions->total();
  $canExport = auth()->user()?->can('export', $form);
@endphp
<x-formbuilder::admin :title="'Submissions — '.$form->name" wide>
  <div class="fba-toolbar">
    <a href="{{ $fb->admin('forms.index') }}">&larr; All forms</a>
    <div class="fba-actions">
      <a href="{{ $fb->admin('forms.edit', $form) }}" class="fba-btn fba-btn--ghost fba-btn--sm">Open builder</a>
      @if ($canExport && $total > 0)
        {{-- Without JavaScript this link still downloads everything as Excel. --}}
        <a href="{{ $fb->admin('forms.submissions.export', $form) }}" class="fba-btn fba-btn--primary fba-btn--sm" data-fba-download-open="all">Download all ({{ $total }})</a>
      @endif
    </div>
  </div>

  <p class="fba-muted" style="margin-top:0">
    {{ $total }} {{ \Illuminate\Support\Str::plural('submission', $total) }}.
    The table shows a few summary fields (tick &ldquo;Show in submissions list&rdquo; on a field in the builder to choose them); open a submission for every value.
  </p>

  <div class="fba-listbar" data-fba-selection data-total="{{ $total }}">
    <div class="fba-listbar__selection">
      @if ($canExport && $total > 0)
        <span class="fba-listbar__count" data-fba-selection-count aria-live="polite">No submissions selected</span>
        <button type="button" class="fba-btn fba-btn--primary fba-btn--sm" data-fba-download-open="selected" disabled>Download selected</button>
        <button type="button" class="fba-btn fba-btn--ghost fba-btn--sm" data-fba-selection-clear hidden>Clear selection</button>
      @endif
    </div>
    <form method="GET" action="{{ $fb->admin('forms.submissions.index', $form) }}" class="fba-perpage">
      <label for="fba-per-page">Show</label>
      <select id="fba-per-page" name="per_page" data-fba-autosubmit>
        @foreach ($perPageOptions as $option)
          <option value="{{ $option }}" @selected((string) $perPage === (string) $option)>{{ $option === 'all' ? 'All ('.$total.')' : $option }}</option>
        @endforeach
      </select>
      <span>per page</span>
      <noscript><button type="submit" class="fba-btn fba-btn--ghost fba-btn--sm">Apply</button></noscript>
    </form>
  </div>

  <div class="fba-card fba-card--flush">
    <table class="fba-table fba-table--submissions">
      <thead>
        <tr>
          @if ($canExport)
            <th class="fba-col-check"><input type="checkbox" data-fba-select-page aria-label="Select every submission on this page" @disabled($rows->isEmpty())></th>
          @endif
          <th>ID</th><th>Submitted at</th>
          @foreach ($summaryFields as $field)<th>{{ $field->label }}</th>@endforeach
          <th></th>
        </tr>
      </thead>
      <tbody>
        @forelse ($rows as $row)
          @php $s = $row['submission']; @endphp
          <tr>
            @if ($canExport)
              <td class="fba-col-check"><input type="checkbox" value="{{ $s->id }}" data-fba-select-row aria-label="Select submission #{{ $s->id }}"></td>
            @endif
            <td>#{{ $s->id }}</td>
            <td style="white-space:nowrap">{{ $s->submitted_at->format('j M Y, g:i A') }}</td>
            @foreach ($row['cells'] as $cell)
              <td style="max-width:260px;overflow:hidden;text-overflow:ellipsis">{{ \Illuminate\Support\Str::limit((string) $cell, 80) ?: '—' }}</td>
            @endforeach
            <td style="text-align:right">
              <div class="fba-actions">
                <a href="{{ $fb->admin('forms.submissions.show', [$form, $s]) }}" class="fba-btn fba-btn--ghost fba-btn--sm">View</a>
                @can('editSubmissions', $form)
                  <a href="{{ $fb->admin('forms.submissions.edit', [$form, $s]) }}" class="fba-btn fba-btn--ghost fba-btn--sm">Edit</a>
                @endcan
                @can('deleteSubmissions', $form)
                  <form method="POST" action="{{ $fb->admin('forms.submissions.destroy', [$form, $s]) }}"
                    onsubmit="return confirm('Delete submission #{{ $s->id }} for good? Its answers and uploaded images are removed. This cannot be undone.')">
                    @csrf
                    @method('DELETE')
                    <button type="submit" class="fba-btn fba-btn--danger fba-btn--sm">Delete</button>
                  </form>
                @endcan
              </div>
            </td>
          </tr>
        @empty
          <tr><td colspan="{{ ($canExport ? 4 : 3) + $summaryFields->count() }}" class="fba-empty">No submissions yet.</td></tr>
        @endforelse
      </tbody>
    </table>
  </div>
  <div class="fba-pagination">{{ $submissions->links('formbuilder::admin._pagination') }}</div>

  @if ($canExport && $total > 0)
    <dialog class="fba-dialog" data-fba-download-dialog aria-labelledby="fba-download-title">
      <form method="POST" action="{{ $fb->admin('forms.submissions.download', $form) }}" data-fba-download-form>
        @csrf
        <input type="hidden" name="scope" value="selected" data-fba-download-scope>
        <div data-fba-download-ids></div>

        <div class="fba-dialog__head">
          <h2 id="fba-download-title">Download submissions</h2>
          <button type="button" class="fba-dialog__close" data-fba-dialog-close aria-label="Close">&times;</button>
        </div>

        <div class="fba-dialog__body">
          <p class="fba-dialog__summary" data-fba-download-summary></p>

          <fieldset class="fba-choice">
            <legend>Which submissions?</legend>
            <label><input type="radio" name="fba_scope_choice" value="selected" data-fba-scope-choice> <span data-fba-scope-selected-label>Selected</span></label>
            <label><input type="radio" name="fba_scope_choice" value="all" data-fba-scope-choice> All submissions ({{ $total }})</label>
          </fieldset>

          <fieldset class="fba-choice">
            <legend>Format</legend>
            <label><input type="radio" name="format" value="xlsx" checked> <span><strong>Excel</strong> (.xlsx) &mdash; one row per submission</span></label>
            <label><input type="radio" name="format" value="zip"> <span><strong>ZIP</strong> &mdash; the Excel file plus every uploaded image</span></label>
          </fieldset>

          <div class="fba-field">
            <label for="fba-download-name">File name <span class="fba-muted" style="font-weight:400">(optional)</span></label>
            <div class="fba-filename">
              <input id="fba-download-name" type="text" name="filename" maxlength="150" autocomplete="off"
                placeholder="Leave empty for a random name" data-fba-download-name>
              <span class="fba-filename__ext" data-fba-download-ext>.xlsx</span>
            </div>
            <p class="fba-help">Letters, numbers, spaces, <code>- _ . ( )</code>. Skip it and a random name like <code>{{ \Illuminate\Support\Str::limit($form->slug, 50, '') }}-{{ now()->format('Y-m-d') }}-k3f9x2qa</code> is used.</p>
          </div>
        </div>

        <div class="fba-dialog__foot">
          <button type="button" class="fba-btn fba-btn--ghost" data-fba-dialog-close>Cancel</button>
          <button type="submit" class="fba-btn fba-btn--primary">Download</button>
        </div>
      </form>
    </dialog>
  @endif
</x-formbuilder::admin>
