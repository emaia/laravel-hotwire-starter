@props(['paginator', 'layout' => 'stacked', 'frame' => null])

@php
    $pagination = (clone $paginator)->appends(request()->query())->onEachSide(1);
@endphp

@if ($pagination->hasPages())
    <div {{
        $attributes->class([
            'min-w-0 border-t pt-4',
        ])
    }} data-listing-pagination>
        <hw:pagination
            :paginator="$pagination"
            :frame="$frame"
            :label="__('Pagination')"
            display="responsive"
            summary
            :previous-label="null"
            :next-label="null"
            :previous-aria-label="__('Previous page')"
            :next-aria-label="__('Next page')"
        />
    </div>
@endif
