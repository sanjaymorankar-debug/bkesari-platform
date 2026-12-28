@props(['menu'])
@php
    $moreActive = collect($menu['more'])->flatten(1)->contains('active', true);
    $moreBadge = collect($menu['more'])->flatten(1)->sum('badge');
    $little = $menu['look'] === \App\Support\Look::LITTLE;
@endphp

{{-- The menu of a look (App\Support\Menu): side menu on wide screens, bottom
     bar on phones. The little ones' bar is two big buttons, and their home
     screen has none: its pictures are the menu. --}}
<div class="contents" data-look="{{ $menu['look'] }}">
    <nav class="k-sidenav look-side" aria-label="{{ __('Education') }}">
        <div class="look-side__inner">
            <ul>
                @foreach ($menu['main'] as $link) <x-look-menu-link :link="$link" /> @endforeach
            </ul>
            @foreach ($menu['more'] as $group => $links)
                @if ($links !== [])
                    <p class="look-side__group" id="menu-{{ $loop->index }}">{{ __($group) }}</p>
                    <ul aria-labelledby="menu-{{ $loop->index }}">
                        @foreach ($links as $link) <x-look-menu-link :link="$link" /> @endforeach
                        @if ($loop->last)
                            <li><button type="button" wire:click="logout" class="look-link"><x-edu-icon name="sign-out" /><span>{{ __('Sign out') }}</span></button></li>
                        @endif
                    </ul>
                @endif
            @endforeach
        </div>
    </nav>

    @unless ($little && request()->routeIs('dashboard.student'))
        <nav class="k-bottomnav look-bar {{ $little ? 'look-bar--little' : '' }}" aria-label="{{ __('Education, quick links') }}">
            @foreach ($menu['main'] as $link)
                <a href="{{ $link['href'] }}" wire:navigate class="edu-nav-link" @if ($link['active']) aria-current="page" @endif>
                    <span class="look-bar__icon"><x-edu-icon :name="$link['icon']" /></span>
                    <span>{{ $link['label'] }}</span>
                </a>
            @endforeach
            @unless ($little)
                <details class="look-more" x-data x-on:click.outside="$el.open = false" x-on:keydown.escape.window="$el.open = false">
                    <summary @if ($moreActive) data-current @endif>
                        <span class="look-bar__icon"><x-edu-icon name="menu" />@if ($moreBadge > 0)<span class="edu-dot" aria-hidden="true"></span>@endif</span>
                        <span>{{ __('More') }}@if ($moreBadge > 0)<span class="k-sr-only">, {{ trans_choice(':count unread|:count unread', $moreBadge) }}</span>@endif</span>
                    </summary>
                    <div class="look-more__sheet">
                        @foreach ($menu['more'] as $group => $links)
                            @if ($links !== [])
                                <p class="look-side__group">{{ __($group) }}</p>
                                <ul>
                                    @foreach ($links as $link) <x-look-menu-link :link="$link" /> @endforeach
                                    @if ($loop->last)
                                        <li><button type="button" wire:click="logout" class="look-link"><x-edu-icon name="sign-out" /><span>{{ __('Sign out') }}</span></button></li>
                                    @endif
                                </ul>
                            @endif
                        @endforeach
                    </div>
                </details>
            @endunless
        </nav>
    @endunless
</div>
