{{-- A location named in history: a link while it exists, plain text after it is deleted --}}
@if ($id)
    <a href="{{ route('storage-locations.show', $id) }}" class="ccc-text-link">{{ $name }}</a>
@elseif ($name)
    <span>{{ $name }}</span> <span class="ccc-cell-sub">Deleted location</span>
@else
    <span class="ccc-muted">—</span>
@endif
