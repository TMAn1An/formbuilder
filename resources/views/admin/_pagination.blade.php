{{--
  The package's own pagination links. Laravel's default view is built for
  Tailwind and draws its arrows as SVGs sized by Tailwind classes; in an
  admin without Tailwind those arrows render page-sized. This one uses only
  fba- classes and text arrows. Used as $paginator->links('formbuilder::admin._pagination').
--}}
@if ($paginator->total() > 0)
  <nav class="fba-pager" role="navigation" aria-label="Pagination">
    <p class="fba-pager__info">
      Showing <strong>{{ $paginator->firstItem() }}</strong>&ndash;<strong>{{ $paginator->lastItem() }}</strong>
      of <strong>{{ $paginator->total() }}</strong>
    </p>
    @if ($paginator->hasPages())
      <ul class="fba-pager__links">
        <li>
          @if ($paginator->onFirstPage())
            <span class="fba-pager__link is-disabled" aria-disabled="true">&lsaquo; Previous</span>
          @else
            <a class="fba-pager__link" href="{{ $paginator->previousPageUrl() }}" rel="prev">&lsaquo; Previous</a>
          @endif
        </li>
        @foreach ($elements as $element)
          @if (is_string($element))
            <li><span class="fba-pager__link is-gap">{{ $element }}</span></li>
          @endif
          @if (is_array($element))
            @foreach ($element as $page => $url)
              <li>
                @if ($page == $paginator->currentPage())
                  <span class="fba-pager__link is-current" aria-current="page">{{ $page }}</span>
                @else
                  <a class="fba-pager__link" href="{{ $url }}">{{ $page }}</a>
                @endif
              </li>
            @endforeach
          @endif
        @endforeach
        <li>
          @if ($paginator->hasMorePages())
            <a class="fba-pager__link" href="{{ $paginator->nextPageUrl() }}" rel="next">Next &rsaquo;</a>
          @else
            <span class="fba-pager__link is-disabled" aria-disabled="true">Next &rsaquo;</span>
          @endif
        </li>
      </ul>
    @endif
  </nav>
@endif
