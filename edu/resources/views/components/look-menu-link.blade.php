@props(['link'])
<li>
    <a href="{{ $link['href'] }}" @unless (str_contains($link['href'], '#')) wire:navigate @endunless class="look-link" @if ($link['active']) aria-current="page" @endif>
        <x-edu-icon :name="$link['icon']" />
        <span>{{ $link['label'] }}</span>
        @if ($link['badge'] > 0)
            <span class="k-badge" aria-label="{{ trans_choice(':count unread|:count unread', $link['badge']) }}">{{ min($link['badge'], 99) }}</span>
        @endif
    </a>
</li>
