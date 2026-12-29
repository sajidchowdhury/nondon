<?php

namespace App\Http\Livewire\Guide;

use App\Shared\Guide\GuideBook;
use Livewire\Attributes\Url;
use Livewire\Component;

/**
 * GuideHome — the Shop Guide's cover page (the owner's request,
 * 2026-12-29): the whole shop in sixty seconds (the journey ribbon) and
 * the nine chapters as cards. Main Branch Admin only (Gate::view-guide —
 * "only main branch admin can see this from dashboard").
 *
 * The language is a query-string property — Bangla is the DEFAULT (the
 * owner: "convert this guideline in very easy to understand bangla not
 * just translation"); the pill on the page switches to English, and the
 * chapter links carry the choice so the book reads in one voice.
 */
class GuideHome extends Component
{
    #[Url]
    public string $lang = 'bn';

    public function mount(): void
    {
        $this->authorize('view-guide');

        // The pill's vocabulary is closed: anything else reads Bangla.
        $this->lang = $this->lang === 'en' ? 'en' : 'bn';
    }

    public function render()
    {
        return view('livewire.guide.home', [
            'lang' => $this->lang,
            'chapters' => GuideBook::chapters($this->lang),
            'journey' => GuideBook::journey($this->lang),
            'labels' => GuideBook::labels($this->lang),
        ])->layout('layouts.app');
    }
}
