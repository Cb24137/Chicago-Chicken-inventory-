{{-- Module 3 sections: [route, active route patterns, icon, label] --}}
@php
    $storageSections = [
        ['storage-locations.index', ['storage-locations.*'], 'storage', 'Overview'],
        ['storage.assignments.index', ['storage.assignments.*'], 'inventory', 'Assignments'],
        ['storage.transfers.index', ['storage.transfers.*'], 'arrow-right', 'Transfers'],
        ['storage.monitoring.index', ['storage.monitoring.*', 'storage.temperatures.*'], 'chart', 'Monitoring'],
        ['storage.activity.index', ['storage.activity.*'], 'activity', 'Activity History'],
    ];
@endphp

@include('storage._styles')

<div class="ccc-tabs-row">
    <nav class="ccc-tabs" aria-label="Storage management sections">
        @foreach ($storageSections as [$sectionRoute, $sectionPatterns, $sectionIcon, $sectionLabel])
            @php $isCurrent = request()->routeIs(...$sectionPatterns); @endphp
            <a href="{{ route($sectionRoute) }}"
               class="ccc-tab {{ $isCurrent ? 'is-active' : '' }}"
               @if ($isCurrent) aria-current="page" @endif>
                <x-icon :name="$sectionIcon" /> {{ $sectionLabel }}
            </a>
        @endforeach
    </nav>
</div>
