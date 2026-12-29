<?php

namespace App\Http\Livewire\Guide;

use App\Shared\Guide\GuideBook;
use Livewire\Attributes\Url;
use Livewire\Component;

/**
 * GuideChapter — one chapter of the Shop Guide: the friendly one-liner,
 * the analogy, the step timeline (WHO does what), the good-to-know list,
 * the real screens to click, and the bespoke diagram where the chapter
 * has one (stock, cash). An unknown slug is a 404, never a leak.
 *
 * The route's segment is named {slug} and it is held in $slug — a public
 * property must never share a route segment's name (Livewire hydrates
 * route params INTO same-named public properties before mount). The
 * language is a query-string property, Bangla by default; the chapter
 * content is resolved in render() so the pill switches the words without
 * losing the page.
 */
class GuideChapter extends Component
{
    public string $slug = '';

    #[Url]
    public string $lang = 'bn';

    public function mount(string $slug): void
    {
        $this->authorize('view-guide');

        if (GuideBook::chapter($slug) === null) {
            abort(404);
        }

        $this->slug = $slug;
        $this->lang = $this->lang === 'en' ? 'en' : 'bn';
    }

    public function render()
    {
        $slugs = GuideBook::slugs();
        $index = (int) array_search($this->slug, $slugs, true);
        $lang = $this->lang;

        return view('livewire.guide.chapter', [
            'lang' => $lang,
            'chapter' => GuideBook::chapter($this->slug, $lang),
            // The breadcrumb's "Chapter N of 9" and the prev/next footer.
            'n' => $index + 1,
            'total' => count($slugs),
            'prev' => $index > 0 ? GuideBook::chapter($slugs[$index - 1], $lang) : null,
            'next' => $index < count($slugs) - 1 ? GuideBook::chapter($slugs[$index + 1], $lang) : null,
            'labels' => GuideBook::labels($lang),
        ])->layout('layouts.app');
    }
}
