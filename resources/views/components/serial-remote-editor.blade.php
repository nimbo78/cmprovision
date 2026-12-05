@props(['editor', 'title'])
<dialog id="sc-{{ $editor }}" class="sc-sheet" aria-labelledby="sc-{{ $editor }}-title" @if (request()->query('edit') === $editor) open @endif>
    <header class="sc-sheet-heading">
        <h2 id="sc-{{ $editor }}-title">{{ $title }}</h2>
        <a class="cmp-btn cmp-btn-secondary" data-sc-close href="{{ route('serial-console.remote-access') }}" aria-label="Close editor">×</a>
    </header>
    <div class="sc-sheet-body">{{ $slot }}</div>
    <footer class="sc-sheet-foot">
        <a class="cmp-btn cmp-btn-secondary" data-sc-close href="{{ route('serial-console.remote-access') }}">Cancel</a>
        {{ $submit ?? '' }}
    </footer>
</dialog>
