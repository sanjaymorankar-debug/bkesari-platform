<?php

namespace App\View\Components;

use App\Services\SchoolNoticeService;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\View\Component;
use Illuminate\View\View;

/** Notices the signed-in person has not opened, for the top of a dashboard. */
class NewNotices extends Component
{
    public Collection $notices;

    public function __construct(SchoolNoticeService $service)
    {
        $this->notices = $service->unread(Auth::user());
    }

    public function render(): View
    {
        return view('components.new-notices');
    }
}
