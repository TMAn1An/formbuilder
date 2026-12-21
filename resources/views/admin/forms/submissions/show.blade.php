@php
  $files = $submission->files->keyBy('id');
  $edits = $submission->metadata['edits'] ?? [];
  $lastEdit = $edits !== [] ? $edits[array_key_last($edits)] : null;
  $answered = $submission->values->filter(fn ($v) => $v->display_value !== null && $v->display_value !== '')->count();
@endphp
<x-formbuilder::admin :title="'Submission #'.$submission->id.' — '.$form->name">
  <div class="fba-subnav">
    <a href="{{ $fb->admin('forms.submissions.index', $form) }}" class="fba-subnav__back">&larr; All submissions</a>
    <div class="fba-subnav__pager">
      <span class="fba-muted">{{ $position }} of {{ $total }}</span>
      @if ($newer)
        <a href="{{ $fb->admin('forms.submissions.show', [$form, $newer]) }}" class="fba-btn fba-btn--ghost fba-btn--sm" rel="prev" title="Newer submission (#{{ $newer->id }})">&lsaquo; Newer</a>
      @else
        <span class="fba-btn fba-btn--ghost fba-btn--sm" aria-disabled="true" style="opacity:.45">&lsaquo; Newer</span>
      @endif
      @if ($older)
        <a href="{{ $fb->admin('forms.submissions.show', [$form, $older]) }}" class="fba-btn fba-btn--ghost fba-btn--sm" rel="next" title="Older submission (#{{ $older->id }})">Older &rsaquo;</a>
      @else
        <span class="fba-btn fba-btn--ghost fba-btn--sm" aria-disabled="true" style="opacity:.45">Older &rsaquo;</span>
      @endif
    </div>
  </div>

  <section class="fba-card fba-subhead">
    <div class="fba-subhead__top">
      <div>
        <p class="fba-subhead__eyebrow">{{ $form->name }}</p>
        <h2 class="fba-subhead__title">Submission #{{ $submission->id }}</h2>
        <p class="fba-subhead__when">{{ $submission->submitted_at->format('l, j F Y \a\t g:i A') }}</p>
      </div>
      <div class="fba-actions">
        @can('editSubmissions', $form)
          <a href="{{ $fb->admin('forms.submissions.edit', [$form, $submission]) }}" class="fba-btn fba-btn--primary fba-btn--sm">Edit answers</a>
        @endcan
        @can('deleteSubmissions', $form)
          <form method="POST" action="{{ $fb->admin('forms.submissions.destroy', [$form, $submission]) }}"
            onsubmit="return confirm('Delete submission #{{ $submission->id }} for good? Its answers and uploaded images are removed. This cannot be undone.')">
            @csrf
            @method('DELETE')
            <button type="submit" class="fba-btn fba-btn--danger fba-btn--sm">Delete</button>
          </form>
        @endcan
      </div>
    </div>

    <dl class="fba-facts">
      <div><dt>Submitted by</dt><dd>{{ $submission->submitter?->name ?? 'Public visitor' }}</dd></div>
      <div><dt>Answered</dt><dd>{{ $answered }} of {{ $submission->values->count() }} fields</dd></div>
      <div><dt>Form version</dt><dd>{{ $submission->form_version ?? '—' }}</dd></div>
      @if (! empty($submission->metadata['ip']))
        <div><dt>IP address</dt><dd>{{ $submission->metadata['ip'] }}</dd></div>
      @endif
      @if ($lastEdit)
        <div><dt>Edited</dt><dd>{{ count($edits) }} {{ count($edits) === 1 ? 'time' : 'times' }}, last {{ \Illuminate\Support\Carbon::parse($lastEdit['at'])->format('j M Y, g:i A') }}</dd></div>
      @endif
    </dl>
  </section>

  <section class="fba-card fba-card--flush fba-answers">
    <header class="fba-answers__head">
      <h3>Answers</h3>
      <span class="fba-muted">Labels as they were when submitted</span>
    </header>

    @forelse ($submission->values as $value)
      @php
        $current = $value->form_field_id ? $currentFields->get($value->form_field_id) : null;
        $file = is_array($value->value) && isset($value->value['file_id']) ? $files->get($value->value['file_id']) : null;
        $type = $value->field_type_snapshot;
        $display = $value->display_value;
        $empty = $display === null || $display === '';
        // A checkbox group's display value is its option labels joined by ", ";
        // show them as tags when that split is unambiguous.
        $tags = $type === 'checkbox_group' && is_array($value->value) && ! $empty
          ? explode(', ', $display) : null;
        if ($tags !== null && count($tags) !== count($value->value)) {
          $tags = null;
        }
      @endphp
      <div class="fba-answer">
        <div class="fba-answer__q">
          <span class="fba-answer__label">{{ $value->field_label_snapshot }}</span>
          <code class="fba-answer__key">{{ $value->field_key }}</code>
          @if ($current && $current->label !== $value->field_label_snapshot)
            <span class="fba-help">Now labelled &ldquo;{{ $current->label }}&rdquo;</span>
          @endif
          @if (! $current)
            <span class="fba-badge fba-badge--archived">field removed</span>
          @elseif (! $current->is_active)
            <span class="fba-badge fba-badge--archived">field archived</span>
          @endif
        </div>
        <div class="fba-answer__a">
          @if ($file)
            @php $fileUrl = $fb->admin('forms.submissions.file', [$form, $submission, $file]); @endphp
            <figure class="fba-image">
              <a href="{{ $fileUrl }}" target="_blank" rel="noopener" class="fba-image__frame">
                <img src="{{ $fileUrl }}" alt="{{ $value->field_label_snapshot }}" loading="lazy">
              </a>
              <figcaption>
                <span class="fba-image__name" title="{{ $file->original_name }}">{{ $file->original_name }}</span>
                <span class="fba-muted">{{ number_format($file->size / 1024, 1) }} KB @if ($file->width) &middot; {{ $file->width }}&times;{{ $file->height }} px @endif</span>
                <span class="fba-actions" style="justify-content:flex-start">
                  <a href="{{ $fileUrl }}" target="_blank" rel="noopener" class="fba-btn fba-btn--ghost fba-btn--sm">Open</a>
                  <a href="{{ $fileUrl }}?download=1" class="fba-btn fba-btn--ghost fba-btn--sm">Download</a>
                </span>
              </figcaption>
            </figure>
          @elseif ($type === 'image')
            <span class="fba-answer__none">{{ $empty ? 'No image uploaded' : 'Image no longer available ('.$display.')' }}</span>
          @elseif ($empty)
            <span class="fba-answer__none">No answer</span>
          @elseif ($tags !== null)
            <ul class="fba-tags">@foreach ($tags as $tag)<li>{{ $tag }}</li>@endforeach</ul>
          @elseif ($type === 'checkbox')
            <span class="fba-badge {{ $display === 'Yes' ? 'fba-badge--active' : 'fba-badge--archived' }}">{{ $display }}</span>
          @elseif ($type === 'email')
            <a href="mailto:{{ $display }}">{{ $display }}</a>
          @elseif ($type === 'phone')
            <a href="tel:{{ preg_replace('/[^0-9+]/', '', $display) }}">{{ $display }}</a>
          @else
            <div class="fba-answer__text">{{ $display }}</div>
          @endif
        </div>
      </div>
    @empty
      <p class="fba-empty">This submission has no stored values.</p>
    @endforelse
  </section>
</x-formbuilder::admin>
