<?php

namespace App\Http\Livewire\Guide;

use App\Shared\Guide\GuideBook;
use Livewire\Component;

/**
 * GuideHome — the Shop Guide's cover page (the owner's request,
 * 2026-12-29): the whole shop in sixty seconds (the journey ribbon) and
 * the nine chapters as cards. Main Branch Admin only (Gate::view-guide —
 * "only main branch admin can see this from dashboard").
 */
class GuideHome extends Component
{
    public function mount(): void
    {
        $this->authorize('view-guide');
    }

    public function render()
    {
        return view('livewire.guide.home', [
            'chapters' => GuideBook::chapters(),
            'journey' => GuideBook::journey(),
        ])->layout('layouts.app');
    }
}
