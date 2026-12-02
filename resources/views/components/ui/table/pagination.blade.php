{{-- Table kit pagination (docs/22 §2.3). Wraps Laravel's Tailwind
     pagination view — pass the paginator from WithPagination. --}}
@props(['paginator'])

{{ $paginator->links() }}
