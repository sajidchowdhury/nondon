<?php

namespace App\Http\Livewire\Guide;

use App\Shared\Guide\GuideBook;
use Livewire\Component;

/**
 * GuideChapter — one chapter of the Shop Guide: the friendly one-liner,
 * the analogy, the step timeline (WHO does what), the good-to-know list,
 * the real screens to click, and the bespoke diagram where the chapter
 * has one (stock, cash). An unknown slug is a 404, never a leak.
 *
 * The route's segment is named {slug} and the book is held in $book — a
 * public property must never share a route segment's name (Livewire
 * hydrates route params INTO same-named public properties before mount).
 */
class GuideChapter extends Component
{
    /** @var array<string, mixed> the chapter's content from GuideBook */
    public array $book = [];

    /** @var array<string, mixed>|null the previous / next chapter in the book */
    public ?array $prev = null;

    public ?array $next = null;

    public function mount(string $slug): void
    {
        $this->authorize('view-guide');

        $found = GuideBook::chapter($slug);

        if ($found === null) {
            abort(404);
        }

        $this->book = $found;

        $chapters = GuideBook::chapters();
        $index = (int) array_search($slug, GuideBook::slugs(), true);
        $this->prev = $index > 0 ? $chapters[$index - 1] : null;
        $this->next = $index < count($chapters) - 1 ? $chapters[$index + 1] : null;
    }

    public function render()
    {
        return view('livewire.guide.chapter', [
            'chapter' => $this->book,
            // The breadcrumb's "Chapter N of 9" and the prev/next footer.
            'n' => (int) array_search($this->book['slug'], GuideBook::slugs(), true) + 1,
            'total' => count(GuideBook::chapters()),
        ])->layout('layouts.app');
    }
}
